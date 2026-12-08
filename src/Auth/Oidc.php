<?php

declare(strict_types=1);

namespace Newsstand\Auth;

/**
 * The OpenID Connect client for NETWORK XXIII's central login (Ory Hydra at login.networkxxiii.de):
 * authorization code flow with PKCE (S256), a confidential client (client_secret_basic), ID tokens
 * signed RS256 or ES256 and checked against the provider's JWKS.
 *
 * Discovery and keys are cached in files for an hour (a key the cache does not know triggers one
 * refetch, for key rotation). HTTP goes through the injected $http closure, so tests never connect.
 */
final class Oidc
{
    private const CACHE_TTL = 3600;
    private const CLOCK_SKEW = 60;

    /** @var \Closure(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private \Closure $http;

    /**
     * @param \Closure(string, string, array<string, string>, ?string): array{status: int, body: string} $http
     *        method, URL, headers, body => status and body
     */
    public function __construct(
        private readonly string $issuer,
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly string $cacheDir,
        \Closure $http,
        private readonly string $scope = 'openid email',
    ) {
        $this->http = $http;
    }

    /** A random URL-safe value for state, nonce or the PKCE verifier. */
    public static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** $silent adds prompt=none: the provider answers at once, with a code or with an error such as login_required. */
    public function authorizationUrl(string $state, string $nonce, string $verifier, bool $silent = false): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return $this->endpoint('authorization_endpoint') . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => $this->scope,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ] + ($silent ? ['prompt' => 'none'] : []), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the authorization code and returns the verified ID token's claims plus the raw token
     * (kept only as id_token_hint for logout).
     *
     * @return array{claims: array<string, mixed>, id_token: string}
     */
    public function finish(string $code, string $verifier, string $nonce, ?int $now = null): array
    {
        $res = ($this->http)('POST', $this->endpoint('token_endpoint'), [
            'Authorization' => 'Basic ' . base64_encode(rawurlencode($this->clientId) . ':' . rawurlencode($this->clientSecret)),
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'code_verifier' => $verifier,
        ], '', '&', PHP_QUERY_RFC3986));
        $data = $res['status'] === 200 ? json_decode($res['body'], true) : null;
        if (!is_array($data) || !is_string($data['id_token'] ?? null)) {
            throw new OidcException('The login service did not return an ID token (HTTP ' . $res['status'] . ')');
        }
        return ['claims' => $this->verifyIdToken($data['id_token'], $nonce, $now), 'id_token' => $data['id_token']];
    }

    /** @return array<string, mixed> the claims of a valid ID token for this client and nonce */
    public function verifyIdToken(string $jwt, string $nonce, ?int $now = null): array
    {
        $now ??= time();
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new OidcException('Malformed ID token');
        }
        $header = json_decode((string) Jwk::b64($parts[0]), true);
        $claims = json_decode((string) Jwk::b64($parts[1]), true);
        $sig = Jwk::b64($parts[2]);
        if (!is_array($header) || !is_array($claims) || $sig === null) {
            throw new OidcException('Malformed ID token');
        }
        $alg = $header['alg'] ?? '';
        if ($alg === 'ES256') {
            $sig = Jwk::ecdsaToDer($sig);
        } elseif ($alg !== 'RS256') {
            throw new OidcException("Unsupported ID token algorithm: $alg");
        }
        $pem = $this->key(is_string($header['kid'] ?? null) ? $header['kid'] : null, $alg === 'ES256' ? 'EC' : 'RSA');
        if ($sig === null || $pem === null || openssl_verify($parts[0] . '.' . $parts[1], $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw new OidcException('ID token signature is not valid');
        }
        $aud = (array) ($claims['aud'] ?? []);
        $problems = [
            'issuer' => ($claims['iss'] ?? null) !== $this->issuer,
            'audience' => !in_array($this->clientId, $aud, true) || (count($aud) > 1 && ($claims['azp'] ?? null) !== $this->clientId),
            'expired' => !is_int($claims['exp'] ?? null) || $claims['exp'] < $now - self::CLOCK_SKEW,
            'issued in the future' => !is_int($claims['iat'] ?? null) || $claims['iat'] > $now + self::CLOCK_SKEW,
            'nonce' => !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce']),
        ];
        foreach ($problems as $what => $bad) {
            if ($bad) {
                throw new OidcException("ID token rejected: $what");
            }
        }
        return $claims;
    }

    /** Where to send the browser to end the central session too, or null when the provider has no such endpoint. */
    public function logoutUrl(string $idToken, string $postLogoutUri): ?string
    {
        $endpoint = $this->discovery()['end_session_endpoint'] ?? null;
        if (!is_string($endpoint) || !str_starts_with($endpoint, 'https://')) {
            return null;
        }
        return $endpoint . '?' . http_build_query(['id_token_hint' => $idToken, 'post_logout_redirect_uri' => $postLogoutUri], '', '&', PHP_QUERY_RFC3986);
    }

    private function endpoint(string $name): string
    {
        $url = $this->discovery()[$name] ?? null;
        if (!is_string($url) || !str_starts_with($url, 'https://')) {
            throw new OidcException("The login service has no usable $name");
        }
        return $url;
    }

    /** @return array<string, mixed> */
    private function discovery(): array
    {
        return $this->cached('discovery', function (): array {
            $doc = $this->getJson(rtrim($this->issuer, '/') . '/.well-known/openid-configuration');
            if (($doc['issuer'] ?? null) !== $this->issuer) {
                throw new OidcException('The login service reports a different issuer');
            }
            return $doc;
        });
    }

    private function key(?string $kid, string $kty): ?string
    {
        foreach ([false, true] as $refresh) {
            $jwks = $this->cached('jwks', function (): array {
                $url = $this->endpoint('jwks_uri');
                return $this->getJson($url);
            }, $refresh);
            foreach ($jwks['keys'] ?? [] as $jwk) {
                if (!is_array($jwk) || ($jwk['kty'] ?? null) !== $kty || (($jwk['use'] ?? 'sig') !== 'sig')) {
                    continue;
                }
                if ($kid === null || ($jwk['kid'] ?? null) === $kid) {
                    $pem = Jwk::toPem($jwk);
                    if ($pem !== null) {
                        return $pem;
                    }
                }
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function getJson(string $url): array
    {
        $res = ($this->http)('GET', $url, ['Accept' => 'application/json'], null);
        $data = $res['status'] === 200 ? json_decode($res['body'], true) : null;
        if (!is_array($data)) {
            throw new OidcException("The login service is not answering properly ($url: HTTP {$res['status']})");
        }
        return $data;
    }

    /**
     * @param \Closure(): array<string, mixed> $fetch
     * @return array<string, mixed>
     */
    private function cached(string $name, \Closure $fetch, bool $refresh = false): array
    {
        $file = $this->cacheDir . '/' . $name . '-' . substr(hash('sha256', $this->issuer), 0, 16) . '.json';
        if (!$refresh && is_file($file) && filemtime($file) > time() - self::CACHE_TTL) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                return $data;
            }
        }
        $data = $fetch();
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0700, true);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($data)) !== false) {
            @rename($tmp, $file);
        }
        return $data;
    }

    /**
     * HTTPS with PHP's own stream wrapper (Roanoke's PHP has no curl): certificate checks on, no redirects,
     * a short timeout and a size cap.
     *
     * @return \Closure(string, string, array<string, string>, ?string): array{status: int, body: string}
     */
    public static function streamHttp(int $timeout = 10): \Closure
    {
        return static function (string $method, string $url, array $headers, ?string $body) use ($timeout): array {
            if (!str_starts_with($url, 'https://')) {
                throw new OidcException('Refusing a non-HTTPS request to the login service');
            }
            $lines = [];
            foreach ($headers + ['User-Agent' => 'Newsstand'] as $k => $v) {
                $lines[] = "$k: $v";
            }
            $context = stream_context_create([
                'http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body ?? '',
                    'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $data = @file_get_contents($url, false, $context, 0, 1048576);
            $status = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $status = (int) $m[1];
                }
            }
            if ($data === false) {
                throw new OidcException('Cannot reach the login service');
            }
            return ['status' => $status, 'body' => $data];
        };
    }
}

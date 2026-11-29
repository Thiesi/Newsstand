<?php

declare(strict_types=1);

use Newsstand\Auth\Jwk;
use Newsstand\Auth\Oidc;
use Newsstand\Auth\OidcException;

/** A fake central login service: discovery, JWKS and a token endpoint, with its own signing key. */
final class FakeIdp
{
    public const ISSUER = 'https://login.example/';
    public string $alg;
    /** @var list<array{0: string, 1: string}> method and URL of every request */
    public array $requests = [];
    public ?array $lastTokenRequest = null;
    /** Claims for the next ID token (merged over defaults); set 'nonce' from the authorization request. */
    public array $claims = [];
    public int $tokenStatus = 200;
    private OpenSSLAsymmetricKey $key;
    private string $kid = 'k1';

    public function __construct(string $alg = 'RS256')
    {
        $this->alg = $alg;
        $this->rotate();
    }

    public function rotate(): void
    {
        $this->key = $this->alg === 'ES256'
            ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->kid = 'k' . bin2hex(random_bytes(3));
    }

    public function jwks(): array
    {
        $d = openssl_pkey_get_details($this->key);
        $b = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $jwk = $this->alg === 'ES256'
            ? ['kty' => 'EC', 'crv' => 'P-256', 'x' => $b(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => $b(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT))]
            : ['kty' => 'RSA', 'n' => $b($d['rsa']['n']), 'e' => $b($d['rsa']['e'])];
        return ['keys' => [$jwk + ['kid' => $this->kid, 'use' => 'sig', 'alg' => $this->alg]]];
    }

    public function idToken(array $claims = []): string
    {
        $b = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $claims += $this->claims + ['iss' => self::ISSUER, 'aud' => ['newsstand'], 'sub' => 'acct-42', 'email' => 'me@example.com',
            'email_verified' => true, 'iat' => $now, 'exp' => $now + 300, 'nonce' => 'n'];
        $input = $b(json_encode(['alg' => $this->alg, 'kid' => $this->kid, 'typ' => 'JWT'])) . '.' . $b(json_encode($claims));
        openssl_sign($input, $sig, $this->key, OPENSSL_ALGO_SHA256);
        if ($this->alg === 'ES256') {
            $sig = self::derToRaw($sig);
        }
        return $input . '.' . $b($sig);
    }

    public function http(): Closure
    {
        return function (string $method, string $url, array $headers, ?string $body): array {
            $this->requests[] = [$method, $url];
            return match ($url) {
                self::ISSUER . '.well-known/openid-configuration' => ['status' => 200, 'body' => json_encode([
                    'issuer' => self::ISSUER,
                    'authorization_endpoint' => self::ISSUER . 'oauth2/auth',
                    'token_endpoint' => self::ISSUER . 'oauth2/token',
                    'jwks_uri' => self::ISSUER . '.well-known/jwks.json',
                    'end_session_endpoint' => self::ISSUER . 'oauth2/sessions/logout',
                ])],
                self::ISSUER . '.well-known/jwks.json' => ['status' => 200, 'body' => json_encode($this->jwks())],
                self::ISSUER . 'oauth2/token' => $this->token($headers, (string) $body),
                default => ['status' => 404, 'body' => ''],
            };
        };
    }

    private function token(array $headers, string $body): array
    {
        parse_str($body, $form);
        $this->lastTokenRequest = ['headers' => $headers, 'form' => $form];
        return $this->tokenStatus === 200
            ? ['status' => 200, 'body' => json_encode(['access_token' => 'at', 'token_type' => 'bearer', 'id_token' => $this->idToken()])]
            : ['status' => $this->tokenStatus, 'body' => '{"error":"invalid_grant"}'];
    }

    private static function derToRaw(string $der): string
    {
        // SEQUENCE { INTEGER r, INTEGER s } → r || s, 32 bytes each
        $pos = 2;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $out .= str_pad(ltrim(substr($der, $pos + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }
}

function fakeOidc(FakeIdp $idp, ?string $dir = null): Oidc
{
    return new Oidc(FakeIdp::ISSUER, 'newsstand', 's3cret', 'https://news.example/login/callback', $dir ?? tempDir(), $idp->http());
}

test('oidc: authorization URL carries state, nonce and an S256 code challenge', function () {
    $url = fakeOidc(new FakeIdp())->authorizationUrl('st', 'no', 'verifier-123');
    ok(str_starts_with($url, FakeIdp::ISSUER . 'oauth2/auth?'), $url);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    eq('code', $q['response_type']);
    eq('newsstand', $q['client_id']);
    eq('https://news.example/login/callback', $q['redirect_uri']);
    eq('openid email', $q['scope']);
    eq(['st', 'no', 'S256'], [$q['state'], $q['nonce'], $q['code_challenge_method']]);
    eq(rtrim(strtr(base64_encode(hash('sha256', 'verifier-123', true)), '+/', '-_'), '='), $q['code_challenge']);
});

test('oidc: code exchange with basic auth and the verifier, RS256 and ES256 ID tokens verified', function () {
    foreach (['RS256', 'ES256'] as $alg) {
        $idp = new FakeIdp($alg);
        $idp->claims = ['nonce' => 'the-nonce'];
        $result = fakeOidc($idp)->finish('the-code', 'the-verifier', 'the-nonce');
        eq('me@example.com', $result['claims']['email'], $alg);
        $req = $idp->lastTokenRequest;
        eq('Basic ' . base64_encode('newsstand:s3cret'), $req['headers']['Authorization']);
        eq(['authorization_code', 'the-code', 'the-verifier', 'https://news.example/login/callback'],
            [$req['form']['grant_type'], $req['form']['code'], $req['form']['code_verifier'], $req['form']['redirect_uri']]);
    }
});

test('oidc: wrong nonce, issuer, audience, expiry or signature are rejected', function () {
    $idp = new FakeIdp();
    $oidc = fakeOidc($idp);
    $bad = [
        'nonce' => $idp->idToken(['nonce' => 'other']),
        'issuer' => $idp->idToken(['iss' => 'https://evil.example/']),
        'audience' => $idp->idToken(['aud' => ['someone-else']]),
        'azp' => $idp->idToken(['aud' => ['newsstand', 'other'], 'azp' => 'other']),
        'expired' => $idp->idToken(['exp' => time() - 120]),
        'future' => $idp->idToken(['iat' => time() + 600]),
    ];
    foreach ($bad as $what => $jwt) {
        throws(fn () => $oidc->verifyIdToken($jwt, 'n'), OidcException::class, $what);
    }
    $good = $idp->idToken();
    [$h, $p, $s] = explode('.', $good);
    $claims = json_decode(Jwk::b64($p), true);
    $claims['email'] = 'admin@example.com';
    $forged = $h . '.' . rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=') . '.' . $s;
    throws(fn () => $oidc->verifyIdToken($forged, 'n'), OidcException::class, 'tampered claims');
    $none = rtrim(strtr(base64_encode('{"alg":"none"}'), '+/', '-_'), '=') . ".$p.";
    throws(fn () => $oidc->verifyIdToken($none, 'n'), OidcException::class, 'alg none');
    eq('me@example.com', $oidc->verifyIdToken($good, 'n')['email']);
});

test('oidc: discovery and keys are cached, and a rotated key is fetched once', function () {
    $idp = new FakeIdp();
    $dir = tempDir();
    fakeOidc($idp, $dir)->verifyIdToken($idp->idToken(), 'n');
    $before = count($idp->requests);
    fakeOidc($idp, $dir)->verifyIdToken($idp->idToken(), 'n');
    eq($before, count($idp->requests), 'second login uses the cache');
    $idp->rotate();
    eq('me@example.com', fakeOidc($idp, $dir)->verifyIdToken($idp->idToken(), 'n')['email'], 'new key after rotation');
    eq($before + 1, count($idp->requests), 'exactly one JWKS refetch');
});

test('oidc: a failed code exchange and a logout URL', function () {
    $idp = new FakeIdp();
    $idp->tokenStatus = 400;
    throws(fn () => fakeOidc($idp)->finish('c', 'v', 'n'), OidcException::class);
    $url = fakeOidc($idp)->logoutUrl('the.id.token', 'https://news.example/');
    ok(str_starts_with((string) $url, FakeIdp::ISSUER . 'oauth2/sessions/logout?id_token_hint=the.id.token&post_logout_redirect_uri=https%3A%2F%2Fnews.example%2F'), (string) $url);
});

<?php

declare(strict_types=1);

namespace Newsstand\Auth;

/**
 * Short-lived signed tokens that let Newsstand post as a logged-in user without knowing their password.
 *
 * Newsstand sends them to INN's loopback listener as the AUTHINFO password:
 *
 *   AUTHINFO USER alice@example.org
 *   AUTHINFO PASS nxt1.<payload>.<signature>
 *
 *   payload    base64url (no padding) of {"v":1,"sub":"<address>","svc":"newsstand","iat":…,"exp":…,"jti":"<32 hex>"}
 *   signature  base64url of the ECDSA P-256 / SHA-256 signature (DER) over the ASCII string "nxt1.<payload>"
 *
 * INN's authenticator holds only the public key. It accepts a token only on the loopback listener, only
 * for the AUTHINFO USER it names, only while it is fresh and only once (jti), and then asks the central
 * account check whether the account is active and has the newsstand service. The private key is readable
 * by the web user only and never in the repository (bin/make-post-token-key.php creates the pair).
 */
final class PostToken
{
    public const PREFIX = 'nxt1.';
    public const LIFETIME = 60;

    /** A fresh token for $address, signed with the private key in PEM file $keyFile. */
    public static function sign(string $address, string $keyFile, ?int $now = null): string
    {
        $pem = @file_get_contents($keyFile);
        $key = $pem === false ? false : openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new \RuntimeException('Cannot read the post-token signing key');
        }
        $details = openssl_pkey_get_details($key);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
            throw new \RuntimeException('The post-token signing key must be an EC P-256 key');
        }
        $now ??= time();
        $payload = self::b64(json_encode([
            'v' => 1,
            'sub' => mb_strtolower($address),
            'svc' => 'newsstand',
            'iat' => $now,
            'exp' => $now + self::LIFETIME,
            'jti' => bin2hex(random_bytes(16)),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (!openssl_sign(self::PREFIX . $payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Cannot sign the post token');
        }
        return self::PREFIX . $payload . '.' . self::b64($signature);
    }

    /**
     * Checks a token the way INN's authenticator is meant to (minus the replay cache and the account
     * check). Used by tests and bin/check-server.php; INN has its own implementation.
     *
     * @return array<string, mixed>|null the payload when valid
     */
    public static function verify(string $token, string $user, string $publicPem, ?int $now = null): ?array
    {
        $now ??= time();
        if (!str_starts_with($token, self::PREFIX) || substr_count($token, '.') !== 2) {
            return null;
        }
        [, $payload, $signature] = explode('.', $token);
        $key = openssl_pkey_get_public($publicPem);
        $sig = self::unb64($signature);
        if ($key === false || $sig === null || openssl_verify(self::PREFIX . $payload, $sig, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        $json = self::unb64($payload);
        $data = $json === null ? null : json_decode($json, true);
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || ($data['svc'] ?? null) !== 'newsstand'
            || ($data['sub'] ?? null) !== mb_strtolower($user) || !is_int($data['iat'] ?? null) || !is_int($data['exp'] ?? null)
            || !is_string($data['jti'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $data['jti'])
            || $data['iat'] > $now + 30 || $data['exp'] <= $now - 30 || $data['exp'] - $data['iat'] > 120) {
            return null;
        }
        return $data;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/D', $text)) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        return $bytes === false ? null : $bytes;
    }
}

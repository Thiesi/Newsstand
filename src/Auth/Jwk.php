<?php

declare(strict_types=1);

namespace Newsstand\Auth;

/**
 * Turns JSON Web Keys into PEM public keys for openssl, and JOSE ECDSA signatures into DER. Only what
 * ID-token checks need: RSA keys (RS256) and EC P-256 keys (ES256). No Composer, no sodium.
 */
final class Jwk
{
    /** @param array<string, mixed> $jwk */
    public static function toPem(array $jwk): ?string
    {
        $kty = $jwk['kty'] ?? null;
        if ($kty === 'RSA' && is_string($jwk['n'] ?? null) && is_string($jwk['e'] ?? null)) {
            $n = self::b64($jwk['n']);
            $e = self::b64($jwk['e']);
            if ($n === null || $e === null || strlen($n) < 256) { // at least 2048 bits
                return null;
            }
            $algo = self::seq(self::oid("\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\x00"); // rsaEncryption, NULL
            $key = self::seq(self::int($n) . self::int($e));
            return self::pem($algo, $key);
        }
        if ($kty === 'EC' && ($jwk['crv'] ?? null) === 'P-256' && is_string($jwk['x'] ?? null) && is_string($jwk['y'] ?? null)) {
            $x = self::b64($jwk['x']);
            $y = self::b64($jwk['y']);
            if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
                return null;
            }
            $algo = self::seq(self::oid("\x2a\x86\x48\xce\x3d\x02\x01") . self::oid("\x2a\x86\x48\xce\x3d\x03\x01\x07")); // ecPublicKey, prime256v1
            return self::pem($algo, "\x04" . $x . $y);
        }
        return null;
    }

    /** A JOSE ES256 signature (r || s, 64 bytes) as the DER SEQUENCE openssl_verify expects. */
    public static function ecdsaToDer(string $raw): ?string
    {
        if (strlen($raw) !== 64) {
            return null;
        }
        return self::seq(self::int(substr($raw, 0, 32)) . self::int(substr($raw, 32)));
    }

    public static function b64(string $text): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/D', $text)) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        return $bytes === false ? null : $bytes;
    }

    private static function pem(string $algo, string $key): string
    {
        $spki = self::seq($algo . self::tlv("\x03", "\x00" . $key)); // BIT STRING, no unused bits
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) & 0x80) {
            $bytes = "\x00" . $bytes; // keep it positive
        }
        return self::tlv("\x02", $bytes);
    }

    private static function oid(string $encoded): string
    {
        return self::tlv("\x06", $encoded);
    }

    private static function seq(string $content): string
    {
        return self::tlv("\x30", $content);
    }

    private static function tlv(string $tag, string $content): string
    {
        $len = strlen($content);
        if ($len < 0x80) {
            return $tag . chr($len) . $content;
        }
        $bytes = ltrim(pack('N', $len), "\x00");
        return $tag . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }
}

<?php

declare(strict_types=1);

use Newsstand\Auth\PostToken;

/** A fresh EC P-256 key pair in a temp dir: [private key file, public key PEM]. */
function postTokenKeys(): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $pem);
    $file = tempDir() . '/post-token.key';
    file_put_contents($file, $pem);
    return [$file, openssl_pkey_get_details($key)['key']];
}

test('post token: signed for the address, verifiable with the public key only', function () {
    [$keyFile, $public] = postTokenKeys();
    $token = PostToken::sign('Me@Example.com', $keyFile, 1_800_000_000);
    ok(str_starts_with($token, 'nxt1.') && substr_count($token, '.') === 2, $token);
    ok(preg_match('/^nxt1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token) === 1, 'base64url, no padding');
    $data = PostToken::verify($token, 'me@example.com', $public, 1_800_000_010);
    ok(is_array($data), 'verifies for the lowercased address');
    ok(PostToken::verify($token, 'ME@example.COM', $public, 1_800_000_010) !== null, 'A-Z case of the user does not matter');
    ok(!array_key_exists('sub', $data), 'the address is signed, not sent');
    eq(1_800_000_060, $data['exp']);
    eq('newsstand', $data['svc']);
    ok(PostToken::sign('me@example.com', $keyFile) !== PostToken::sign('me@example.com', $keyFile), 'unique jti per token');
});

test('post token: wrong user, expired, tampered or foreign-key tokens fail', function () {
    [$keyFile, $public] = postTokenKeys();
    [, $otherPublic] = postTokenKeys();
    $t = PostToken::sign('me@example.com', $keyFile, 1_800_000_000);
    eq(null, PostToken::verify($t, 'you@example.com', $public, 1_800_000_000), 'other user');
    eq(null, PostToken::verify($t, 'me@example.com', $public, 1_800_000_091), 'expired (beyond 30 s skew)');
    eq(null, PostToken::verify($t, 'me@example.com', $public, 1_799_999_960), 'issued in the future');
    eq(null, PostToken::verify($t, 'me@example.com', $otherPublic, 1_800_000_000), 'other key');
    [$p, $payload, $sig] = explode('.', $t);
    $forged = rtrim(strtr(base64_encode(str_replace('"exp":1800000060', '"exp":1800000099', base64_decode(strtr($payload, '-_', '+/')))), '+/', '-_'), '=');
    ok($forged !== $payload, 'forgery changed the payload');
    eq(null, PostToken::verify("$p.$forged.$sig", 'me@example.com', $public, 1_800_000_000), 'payload changed');
    eq(null, PostToken::verify('nxt2.' . substr($t, 5), 'me@example.com', $public, 1_800_000_000), 'wrong prefix');
});

test('post token: fits through nnrpd (255 characters of AUTHINFO PASS) even for the longest address', function () {
    [$keyFile, $public] = postTokenKeys();
    // 64 + 1 + 189 = 254 characters, the longest address allowed.
    $address = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 57) . '.org';
    eq(254, strlen($address));
    $longest = 0;
    for ($i = 0; $i < 20; $i++) {  // DER signatures vary between 70 and 72 bytes
        $t = PostToken::sign($address, $keyFile, 4_000_000_000);
        $longest = max($longest, strlen($t));
        ok(PostToken::verify($t, $address, $public, 4_000_000_000) !== null, 'verifies');
    }
    ok($longest <= 250, "at most 250 characters, got $longest");
    eq(null, PostToken::verify(PostToken::PREFIX . str_repeat('A', 300), $address, $public), 'overlong tokens are refused');
});

test('post token: an unusable key is an error, not an unsigned token', function () {
    throws(fn () => PostToken::sign('me@example.com', tempDir() . '/missing.key'), RuntimeException::class);
    $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    openssl_pkey_export($rsa, $pem);
    $file = tempDir() . '/rsa.key';
    file_put_contents($file, $pem);
    throws(fn () => PostToken::sign('me@example.com', $file), RuntimeException::class);
});

<?php

declare(strict_types=1);

/*
 * Creates the key pair for signed post tokens (see src/Auth/PostToken.php):
 *
 *   php bin/make-post-token-key.php /path/to/post-token.key /path/to/post-token.pub
 *
 * The private key (mode 0400) is for Newsstand only: point post_token_key in the config at it and make
 * it readable by the web user alone. The public key goes to INN's loopback authenticator. Refuses to
 * overwrite existing files. Never put either file in the repository.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
[$private, $public] = [$argv[1] ?? '', $argv[2] ?? ''];
if ($private === '' || $public === '') {
    fwrite(STDERR, "usage: php bin/make-post-token-key.php PRIVATE_KEY_FILE PUBLIC_KEY_FILE\n");
    exit(2);
}
foreach ([$private, $public] as $file) {
    if (file_exists($file)) {
        fwrite(STDERR, "$file exists already; not overwriting it\n");
        exit(1);
    }
}
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
if ($key === false || !openssl_pkey_export($key, $pem)) {
    fwrite(STDERR, "cannot create an EC P-256 key\n");
    exit(1);
}
$old = umask(0377);
$ok = file_put_contents($private, $pem) !== false;
umask($old);
$ok = $ok && @chmod($private, 0400);
$ok = $ok && file_put_contents($public, openssl_pkey_get_details($key)['key']) !== false;
if (!$ok) {
    fwrite(STDERR, "cannot write the key files\n");
    exit(1);
}
echo "Private key: $private (mode 0400; give it to the web user only)\nPublic key:  $public (for INN)\n";

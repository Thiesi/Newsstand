<?php

declare(strict_types=1);

namespace Newsstand\Auth;

/**
 * A logged-in user's session. The ID token from the central login (kept only as id_token_hint for
 * logging out there too) is only readable while the cookie's key is at hand.
 */
final class Session
{
    public function __construct(
        public readonly string $user,
        public readonly string $csrf,
        public string $name,
        public readonly int $created,
        public int $seen,
        #[\SensitiveParameter] private readonly string $idToken,
    ) {
    }

    /** The ID token, for ending the central session at logout. Never log or render it. */
    public function idToken(): string
    {
        return $this->idToken;
    }

    public function checkCsrf(string $token): bool
    {
        return $token !== '' && hash_equals($this->csrf, $token);
    }

    public function __debugInfo(): array
    {
        return ['user' => $this->user, 'name' => $this->name, 'created' => $this->created, 'seen' => $this->seen];
    }
}

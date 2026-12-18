<?php

declare(strict_types=1);

namespace Newsstand;

/**
 * Host-specific settings. The file lives outside the repository on the server; its path comes from the
 * NEWSSTAND_CONFIG environment variable. For development, config.local.php in the project root (ignored
 * by git) is used when the variable is not set. See config.example.php.
 */
final class Config
{
    /** @param array<string, mixed> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function load(?string $path = null): self
    {
        $root = dirname(__DIR__);
        $path ??= getenv('NEWSSTAND_CONFIG') ?: $root . '/config.local.php';
        if (!is_file($path)) {
            throw new \RuntimeException("Configuration file not found: $path (copy config.example.php)");
        }
        $values = require $path;
        if (!is_array($values)) {
            throw new \RuntimeException("Configuration file must return an array: $path");
        }
        return self::fromArray($values);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $root = dirname(__DIR__);
        $defaults = [
            'nntp_host' => '127.0.0.1',
            'nntp_port' => 119,
            'nntp_timeout' => 15,
            'var_dir' => $root . '/var',
            'site_url' => 'https://News.NetWorkXXIII.de',
            'main_site_url' => 'https://NetWorkXXIII.de',
            'articles_per_page' => 100,
            'max_article_bytes' => 1048576,
            // New NNTP connections: at most burst + per_minute can start in any 60 seconds. Since 2026-12-18
            // the loopback listener is a standalone nnrpd with no spawn limit, so the budget protects INN's
            // load; it is raised in steps while ops watches it. If the listener ever runs from inetd again,
            // set nntp_spawn_limit to inetd's limit and keep the sum well below it (check-server warns).
            'nntp_budget_per_minute' => 60,
            'nntp_budget_burst' => 20,
            'nntp_spawn_limit' => 0,
            // Tokens of the burst that anonymous readers leave for signed-in ones (reading and posting).
            'nntp_budget_reserved' => 6,
            // Seconds a cached thread list / article counts as fresh, and the age after which cron deletes it.
            'cache_fresh_overview' => 60,
            'cache_fresh_article' => 3600,
            // The same for readers who are not signed in: they are served from the cache for longer, so a
            // crowd of them spends few connections.
            'cache_fresh_overview_anonymous' => 600,
            'cache_fresh_article_anonymous' => 86400,
            'cache_max_age' => 86400,
            // Sessions. session_dir defaults to <var_dir>/sessions.
            'session_dir' => '',
            'session_idle' => 7200,
            'session_lifetime' => 86400,
            // Central login (OpenID Connect). Logging in is unavailable while issuer or client id is empty.
            'oidc_issuer' => '',
            'oidc_client_id' => '',
            'oidc_client_secret' => '',
            // Name of the ID-token claim listing the account's services; empty: not checked here.
            'oidc_services_claim' => '',
            // Cookie the login service sets (for the whole domain) while a central session exists. When a
            // visitor who is not logged in here has it, reading pages try one silent login. Empty: never.
            'oidc_sso_hint_cookie' => 'nx_sso_hint',
            // Private EC P-256 key for post tokens (bin/make-post-token-key.php); readable by the web user only.
            'post_token_key' => '',
            // Post limits per user (docs/PLAN.md): 5 per 10 minutes, 30 per day, at most 3 groups.
            'posts_per_10_minutes' => 5,
            'posts_per_day' => 30,
            'max_crosspost' => 3,
            // Where users change their password and app passwords (PostfixAdmin's user portal). Empty: no link.
            'account_portal_url' => '',
            // Development only: serve /status/data/ from this directory (on the server, Apache does it).
            'status_data_dir' => '',
        ];
        return new self($values + $defaults);
    }

    public function string(string $key): string
    {
        return (string) $this->values[$key];
    }

    public function int(string $key): int
    {
        return (int) $this->values[$key];
    }
}

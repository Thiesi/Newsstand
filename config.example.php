<?php

/*
 * Copy to a path outside the repository and point NEWSSTAND_CONFIG at it (on the server), or copy to
 * config.local.php in the project root (development; ignored by git).
 *
 * nntp_host must be the loopback interface: the client refuses anything else. Never point Newsstand at
 * News.NetWorkXXIII.de or its public address, which is trusted to post without login.
 * Development: tunnel with  ssh -N -L 1119:127.0.0.1:119 thiesi@Roanoke.NetWorkXXIII.de  and use port 1119.
 */

return [
    'nntp_host' => '127.0.0.1',
    'nntp_port' => 119,
    'nntp_timeout' => 15,
    'var_dir' => __DIR__ . '/var',
    'site_url' => 'https://News.NetWorkXXIII.de',
    'main_site_url' => 'https://NetWorkXXIII.de',
    'articles_per_page' => 100,
    'max_article_bytes' => 1048576,
    // New NNTP connections: at most burst + per_minute can start in any 60 seconds. This protects INN's
    // load. If the loopback listener runs from inetd, set nntp_spawn_limit to inetd's limit per 60 s and
    // keep the sum well below it: inetd closes the listener for ten minutes when it is exceeded.
    'nntp_budget_per_minute' => 60,
    'nntp_budget_burst' => 20,
    'nntp_spawn_limit' => 0,
    // Anonymous readers leave this many tokens of the burst for signed-in readers, and are served cached
    // thread lists and articles for longer (seconds), so a crowd of them cannot crowd out the rest.
    'nntp_budget_reserved' => 6,
    'cache_fresh_overview' => 60,
    'cache_fresh_article' => 3600,
    'cache_fresh_overview_anonymous' => 600,
    'cache_fresh_article_anonymous' => 86400,
    'cache_max_age' => 86400,
    // Logins and posting. Sessions live in session_dir (default <var_dir>/sessions; writable by the web
    // user only). The stored password is encrypted with a key that exists only in the visitor's cookie.
    // Cookies are Secure with the __Host- prefix when site_url is https (use http://127.0.0.1:8080 locally).
    'session_dir' => '',
    'session_idle' => 7200,
    'session_lifetime' => 86400,
    // Central login (OpenID Connect) at the station's login service. The secret is written here on the
    // server only; never commit it. Logging in is unavailable while issuer or client id is empty.
    'oidc_issuer' => 'https://login.networkxxiii.de/',
    'oidc_client_id' => '',
    'oidc_client_secret' => '',
    'oidc_services_claim' => 'nx_services',
    // Silent login: visitors already logged in at the login service (which sets this cookie) are logged
    // in here without a prompt, once per browser session. Empty turns it off.
    'oidc_sso_hint_cookie' => 'nx_sso_hint',
    // Private key for signed post tokens (bin/make-post-token-key.php); readable by the web user only.
    'post_token_key' => '/usr/pkg/etc/newsstand/post-token.key',
    'posts_per_10_minutes' => 5,
    'posts_per_day' => 30,
    'max_crosspost' => 3,
    // Where users change their password and app passwords (PostfixAdmin's user portal). Empty: no link.
    'account_portal_url' => '',
    // Development only: serve /status/data/ from this directory, e.g. __DIR__ . '/tests/fixtures/status'.
    // On the server, leave it empty: Apache serves /status/data/ with an Alias to the exporter's output.
    'status_data_dir' => '',
];

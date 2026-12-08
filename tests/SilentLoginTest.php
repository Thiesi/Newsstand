<?php

declare(strict_types=1);

use Newsstand\Web\Request;

/*
 * Silent login: a visitor with the login service's hint cookie (nx_sso_hint) is sent once per browser
 * session to the login service with prompt=none. Uses PostingWorld and FakeIdp from the other tests.
 */

function silentQuery(\Newsstand\Web\Response $r): array
{
    parse_str((string) parse_url((string) ($r->headers['Location'] ?? ''), PHP_URL_QUERY), $q);
    return $q;
}

function loginLog(PostingWorld $w): string
{
    $file = $w->var . '/log/logins.log';
    return is_file($file) ? (string) file_get_contents($file) : '';
}

test('silent login: no hint cookie, no redirect; with it, one prompt=none try that comes back anonymous', function () {
    $w = new PostingWorld();
    $r = $w->get('/g/de.test');
    eq(200, $r->status, 'anonymous visitors and crawlers are never redirected');
    eq([], $w->cookies, 'and get no cookie');

    $w->cookies['nx_sso_hint'] = '1';
    $r = $w->get('/g/de.test/7?ref=x');
    eq(303, $r->status);
    ok(str_starts_with($r->headers['Location'], FakeIdp::ISSUER . 'oauth2/auth?'), 'sent to the login service');
    $q = silentQuery($r);
    eq('none', $q['prompt'] ?? '', 'prompt=none');
    eq('S256', $q['code_challenge_method'] ?? '');
    eq('no-store', $r->headers['Cache-Control']);
    eq('1', $w->cookies['__Host-newsstand-sso'] ?? null, 'marked as tried before leaving');
    ok(isset($w->cookies['__Host-newsstand-login']), 'flow cookie with state, nonce and verifier');

    $r = $w->get('/login/callback?error=login_required&state=' . rawurlencode($q['state']));
    eq(303, $r->status);
    eq('/g/de.test/7?ref=x', $r->headers['Location'], 'back to the page');
    ok(!isset($w->cookies['__Host-newsstand']), 'still anonymous');
    ok(!isset($w->cookies['__Host-newsstand-login']), 'flow cookie gone');
    eq('', loginLog($w), 'the usual refusal is not logged');

    $r = $w->get('/g/de.test/7?ref=x');
    eq(200, $r->status, 'tried once: the page itself now, no loop');
    ok(!str_contains($r->body, 'not logged in'), 'no error message');
    eq(200, $w->get('/')->status, 'and no more tries in this browser session');
});

test('silent login: success logs in with every usual check and clears the marker; logout sets it again', function () {
    $w = new PostingWorld();
    $w->cookies['nx_sso_hint'] = '1';
    $q = silentQuery($w->get('/g/de.test/7'));
    $w->idp->claims = ['nonce' => $q['nonce'], 'email' => 'Me@Example.com'];
    $r = $w->get('/login/callback?code=the-code&state=' . rawurlencode($q['state']));
    eq(303, $r->status);
    eq('/g/de.test/7', $r->headers['Location']);
    ok(isset($w->cookies['__Host-newsstand']), 'logged in');
    ok(!isset($w->cookies['__Host-newsstand-sso']), 'marker cleared: after this session ends, one more try is allowed');
    ok(str_contains(loginLog($w), "me@example.com\t192.0.2.7\tok (silent)"), loginLog($w));
    ok(str_contains($w->get('/g/de.test/7')->body, 'jane.doe@example.com'), 'addresses revealed');

    $w->post('/logout', ['csrf' => $w->csrf()]);
    ok(!isset($w->cookies['__Host-newsstand']), 'logged out');
    eq('1', $w->cookies['__Host-newsstand-sso'] ?? null, 'logout marks the browser session');
    eq(200, $w->get('/')->status, 'no silent login straight after logging out');

    // The account check still applies: without the newsstand service, back to the page anonymous.
    $w = new PostingWorld(['oidc_services_claim' => 'nx_services']);
    $w->cookies['nx_sso_hint'] = '1';
    $q = silentQuery($w->get('/'));
    $w->idp->claims = ['nonce' => $q['nonce'], 'nx_services' => ['mail']];
    $r = $w->get('/login/callback?code=the-code&state=' . rawurlencode($q['state']));
    eq('/', $r->headers['Location']);
    ok(!isset($w->cookies['__Host-newsstand']), 'not logged in');
    ok(str_contains(loginLog($w), 'failed (silent): account lacks the newsstand service'), loginLog($w));
});

test('silent login: only reading pages, never for logged-in users, prefetches or a login in progress', function () {
    $w = new PostingWorld();
    $w->cookies['nx_sso_hint'] = '1';
    foreach (['/login', '/login/callback', '/post?group=de.test', '/g/de.test/7/raw', '/status.js', '/console.css',
              '/status/data/usenet.json', '/nothing-here'] as $uri) {
        $r = $w->get($uri);
        ok(!str_contains((string) ($r->headers['Location'] ?? ''), 'prompt=none'), "no silent login from $uri");
        unset($w->cookies['__Host-newsstand-login']);
    }
    ok(!isset($w->cookies['__Host-newsstand-sso']), 'nothing tried yet');

    $r = $w->app->handleRequest(new Request('HEAD', '/', $w->cookies, [], '192.0.2.7', 'news.example'));
    ok(!isset($r->headers['Location']), 'not for HEAD');
    $r = $w->app->handleRequest(new Request('GET', '/', $w->cookies, [], '192.0.2.7', 'news.example', null, true));
    eq(200, $r->status, 'not for a speculative prefetch');

    $w->startLogin();
    eq(200, $w->get('/browse')->status, 'a login started in another tab is left alone');

    $w = new PostingWorld();
    $w->login();
    $w->cookies['nx_sso_hint'] = '1';
    eq(200, $w->get('/')->status, 'already logged in');

    $w = new PostingWorld(['oidc_sso_hint_cookie' => '']);
    $w->cookies['nx_sso_hint'] = '1';
    eq(200, $w->get('/')->status, 'turned off');
});

test('silent login: other errors are logged; a refusal without our cookie and a cookie-refusing browser cannot loop', function () {
    $w = new PostingWorld();
    $w->cookies['nx_sso_hint'] = '1';
    $q = silentQuery($w->get('/browse'));
    $r = $w->get('/login/callback?error=server_error&state=' . rawurlencode($q['state']));
    eq('/browse', $r->headers['Location'], 'back to the page, no message');
    ok(str_contains(loginLog($w), 'failed (silent): server_error'), loginLog($w));

    $w = new PostingWorld();
    $r = $w->get('/login/callback?error=login_required&state=whatever');
    eq(303, $r->status, 'a refusal without the flow cookie goes quietly to the front page');
    eq('/', $r->headers['Location']);
    eq('1', $w->cookies['__Host-newsstand-sso'] ?? null);

    // A browser that sends the hint but drops every cookie we set: five tries per address in ten minutes.
    $w = new PostingWorld();
    $redirects = 0;
    for ($i = 0; $i < 8; $i++) {
        $w->cookies = ['nx_sso_hint' => '1'];
        $r = $w->get('/');
        if ($r->status === 303) {
            $redirects++;
        }
    }
    eq(5, $redirects, 'the loop breaker stops after five tries');
    $w->cookies = ['nx_sso_hint' => '1'];
    eq(303, $w->get('/', '198.51.100.9')->status, 'other addresses are not affected');
});

test('silent login: consent_required gets one retry without prompt=none, which ends like a silent login', function () {
    $w = new PostingWorld();
    $w->cookies['nx_sso_hint'] = '1';
    $first = silentQuery($w->get('/g/de.test/7'));
    $r = $w->get('/login/callback?error=consent_required&state=' . rawurlencode($first['state']));
    eq(303, $r->status);
    ok(str_starts_with($r->headers['Location'], FakeIdp::ISSUER . 'oauth2/auth?'), 'straight back to the login service');
    $q = silentQuery($r);
    ok(!isset($q['prompt']), 'this time without prompt=none');
    ok($q['state'] !== $first['state'] && $q['nonce'] !== $first['nonce'] && $q['code_challenge'] !== $first['code_challenge'], 'fresh state, nonce and PKCE');
    eq('1', $w->cookies['__Host-newsstand-sso'] ?? null, 'still marked as tried');
    eq('', loginLog($w), 'nothing logged for consent_required');

    $w->idp->claims = ['nonce' => $q['nonce']];
    $r = $w->get('/login/callback?code=the-code&state=' . rawurlencode($q['state']));
    eq('/g/de.test/7', $r->headers['Location'], 'back to the page');
    ok(isset($w->cookies['__Host-newsstand']), 'logged in');
    ok(str_contains(loginLog($w), 'ok (silent)'), loginLog($w));

    // A retry that fails ends quietly too, and there is never a second retry.
    $w = new PostingWorld();
    $w->cookies['nx_sso_hint'] = '1';
    $q = silentQuery($w->get('/browse'));
    $q = silentQuery($w->get('/login/callback?error=consent_required&state=' . rawurlencode($q['state'])));
    $r = $w->get('/login/callback?error=consent_required&state=' . rawurlencode($q['state']));
    eq('/browse', $r->headers['Location'], 'no second retry: back to the page');
    ok(!isset($w->cookies['__Host-newsstand-login']));
    $q = silentQuery($w->get('/login?next=/browse'));
    $r = $w->get('/login/callback?error=access_denied&state=' . rawurlencode($q['state']));
    eq(403, $r->status, 'an ordinary login still reports its errors');
});

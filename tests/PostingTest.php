<?php

declare(strict_types=1);

use Newsstand\Auth\PostToken;
use Newsstand\Auth\SessionStore;
use Newsstand\Auth\Throttle;
use Newsstand\Config;
use Newsstand\Groups\GroupCache;
use Newsstand\Nntp\Client;
use Newsstand\Post\Composer;
use Newsstand\Web\App;
use Newsstand\Web\Request;

/* Login (through a fake central login service), sessions, posting, limits. Nothing is ever posted. */

// ---- sessions ---------------------------------------------------------------------------------

test('sessions: the ID token is only readable with the cookie', function () {
    $dir = tempDir();
    $store = new SessionStore($dir);
    [$cookie, $s] = $store->create('jane.doe@example.com', 'hunter2.id.token');
    eq('hunter2.id.token', $store->load($cookie)->idToken());
    eq('jane.doe@example.com', $store->load($cookie)->user);

    $files = glob("$dir/*.json");
    eq(1, count($files));
    ok(!str_contains((string) file_get_contents($files[0]), 'hunter2'), 'token stored in plain text');
    ok(!str_contains(basename($files[0]), explode('.', $cookie)[0]), 'file named after the raw id');

    [$id] = explode('.', $cookie);
    $otherKey = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    eq(null, $store->load("$id.$otherKey"), 'wrong key accepted');
    eq(null, $store->load('garbage'));
    eq(null, $store->load(null));
});

test('sessions: idle timeout, lifetime, destroy, prune', function () {
    $store = new SessionStore(tempDir(), 100, 1000);
    [$cookie] = $store->create('a@example.com', 'pw', '', 5000);
    ok($store->load($cookie, 5090) !== null, 'still active');
    ok($store->load($cookie, 5180) !== null, 'idle timer was refreshed at 5090');
    eq(null, $store->load($cookie, 5400), 'idle session still valid');

    [$cookie] = $store->create('a@example.com', 'pw', '', 5000);
    for ($t = 5050; $t < 6000; $t += 60) {
        $store->load($cookie, $t);
    }
    eq(null, $store->load($cookie, 6050), 'session outlived its lifetime');

    [$cookie] = $store->create('a@example.com', 'pw');
    $store->destroy($cookie);
    eq(null, $store->load($cookie));

    $store->create('b@example.com', 'pw', '', 1000);
    eq(1, $store->prune(2000));
});

// ---- throttle ---------------------------------------------------------------------------------

test('throttle: sliding window and IPv6 /64 keys', function () {
    $t = new Throttle(tempDir());
    for ($i = 0; $i < 5; $i++) {
        $t->add('k', 1000 + $i);
    }
    eq(5, $t->count('k', 60, 1010));
    eq(56, $t->retryAfter('k', 60, 5, 1004 + 0));
    eq(0, $t->retryAfter('k', 60, 6, 1010));
    eq(0, $t->retryAfter('k', 60, 5, 1061));
    eq(0, $t->count('other', 60, 1010));
    eq(Throttle::ipKey('2001:db8:1:2::5'), Throttle::ipKey('2001:db8:1:2:ffff::1'));
    ok(Throttle::ipKey('2001:db8:1:3::5') !== Throttle::ipKey('2001:db8:1:2::5'));
    eq('ip:192.0.2.1', Throttle::ipKey('192.0.2.1'));
});

// ---- composing --------------------------------------------------------------------------------

test('composer: wrapping at 72, quotes left alone, signature separator kept', function () {
    $long = str_repeat('word ', 30);
    foreach (explode("\n", Composer::wrap($long)) as $line) {
        ok(mb_strlen($line) <= 72, "line too long: $line");
    }
    $quote = '> ' . str_repeat('q', 100);
    eq($quote, Composer::wrap($quote));
    eq("text\n-- \nsig", Composer::wrap("text  \r\n-- \r\nsig"));
    $url = 'https://example.com/' . str_repeat('x', 100);
    eq("see\n$url", Composer::wrap("see $url"), 'long words are not broken');
});

test('composer: reply quote and subject', function () {
    eq("Jane wrote:\n> hello\n>\n>> older\n\n", Composer::quote("hello\n\n> older\n-- \nJane's sig", 'Jane'));
    eq('Re: Hi', Composer::replySubject('Hi'));
    eq('RE: Hi', Composer::replySubject('RE: Hi'));
});

test('composer: headers are encoded, folded and complete', function () {
    $refs = [];
    for ($i = 0; $i < 40; $i++) {
        $refs[] = "<ref$i.abcdefghij@example.com>";
    }
    $lines = Composer::build('jörg@example.com', 'Jörg Müller', ['de.test', 'local.test'], 'Grüße aus Köln', ".dot line\nok", '<id1@news.example>', $refs, ['de.test'], 0);
    $text = implode("\n", $lines);
    ok(str_contains($text, "From: =?UTF-8?B?" . base64_encode('Jörg Müller') . "?= <jörg@example.com>"), 'From');
    ok(str_contains($text, 'Subject: =?UTF-8?B?'), 'Subject encoded');
    ok(str_contains($text, "Newsgroups: de.test,local.test\n"), 'Newsgroups');
    ok(str_contains($text, "Followup-To: de.test\n"), 'Followup-To');
    ok(str_contains($text, 'Content-Type: text/plain; charset=UTF-8'), 'Content-Type');
    ok(str_contains($text, "Date: Thu, 01 Jan 1970 00:00:00 +0000"), 'Date');
    ok(str_contains($text, '<ref0.abcdefghij@example.com>') && str_contains($text, '<ref39.abcdefghij@example.com>'), 'first and last reference kept');
    ok(!str_contains($text, '<ref1.abcdefghij@example.com>'), 'middle references trimmed');
    foreach ($lines as $l) {
        ok(strlen($l) <= 998, 'line over 998 octets');
    }
    eq(".dot line", $lines[count($lines) - 2], 'body kept as typed (the client dot-stuffs)');
    eq('From: "Doe, Jane" <j@example.com>', Composer::build('j@example.com', 'Doe, Jane', ['de.test'], 's', 'b', '<x@y>')[0], 'name with a comma is quoted');
});

test('composer: validation', function () {
    $status = fn (string $g): ?string => ['de.test' => 'y', 'de.mod' => 'm', 'de.closed' => 'n'][$g] ?? null;
    $v = fn (array $g, string $s = 'Subject', string $b = 'Body', array $f = []) => Composer::validate($g, $f, $s, $b, 3, $status);
    eq([], $v(['de.test']));
    eq([], $v(['de.test', 'de.mod']));
    ok(isset($v([])['newsgroups']));
    ok(isset($v(['de.test', 'de.mod', 'a.b', 'c.d'])['newsgroups']), 'crosspost cap');
    ok(isset($v(['de.closed'])['newsgroups']), 'status n');
    ok(isset($v(['no.such'])['newsgroups']));
    ok(isset($v(['de.test'], '')['subject']));
    ok(isset($v(['de.test'], "a\nb")['subject']), 'newline in subject');
    ok(isset($v(['de.test'], 'S', '')['body']));
    ok(isset($v(['de.test'], 'S', "Jane wrote:\n> only quotes")['body']));
    ok(isset($v(['de.test'], 'S', "bad \xFF")['body']));
    ok(isset($v(['de.test'], 'S', 'B', ['no.such'])['followup_to']));
    eq([], $v(['de.test'], 'S', 'B', ['poster']));
});

test('client: AUTHINFO and POST with dot-stuffing', function () {
    $t = new FakeTransport('200 ready (no posting)', [
        'AUTHINFO USER jane@example.com' => '381 PASS required',
        'AUTHINFO PASS secret pw' => '281 Ok',
        'POST' => '340 Ok',
    ]);
    $c = new Client($t);
    ok($c->authinfo('jane@example.com', 'secret pw'));
    eq('Article received', $c->post(['Subject: x', '', '.starts with a dot', '.']));
    eq(['Subject: x', '', '.starts with a dot', '.'], $t->posted);

    $bad = new Client(new FakeTransport('200 ready', ['AUTHINFO USER *' => '381 PASS required', 'AUTHINFO PASS *' => '481 Authentication failed']));
    ok(!$bad->authinfo('jane@example.com', 'wrong'));
    ok(!(new Client(new FakeTransport('200 ready')))->authinfo('a', "x\r\nPOST"), 'CRLF in password');

    $rejected = new Client(new FakeTransport('200 ready', ['POST' => '340 Ok', '.' => '441 Too many groups']));
    eq(441, throws(fn () => $rejected->post(['a']), \Newsstand\Nntp\NntpException::class)->status);
});

// ---- the app ----------------------------------------------------------------------------------

final class PostingWorld
{
    public App $app;
    public string $var;
    public FakeIdp $idp;
    public string $publicKey;
    /** @var list<FakeTransport> */
    public array $transports = [];
    /** When false, INN refuses every token (account disabled or without web access). */
    public bool $innAcceptsTokens = true;
    public string $postReply = '240 Article received';
    public string $postCommandReply = '340 Ok';
    public array $cookies = [];
    private string $authUser = '';

    public function __construct(array $config = [])
    {
        $this->var = tempDir();
        $this->idp = new FakeIdp();
        [$keyFile, $this->publicKey] = postTokenKeys();
        $groups = new GroupCache($this->var . '/cache');
        $groups->store([
            'de.test' => [7, 1, 'y', 'Testing', 0],
            'de.mod' => [1, 1, 'm', 'Moderated', 0],
            'de.closed' => [1, 1, 'n', 'Closed', 0],
        ], time());
        $raw = "From: Jane Doe <jane.doe@example.com>\nNewsgroups: de.test\nSubject: Original\nMessage-ID: <orig.1@example.com>\nReferences: <root.0@example.com>\nDate: Wed, 11 Nov 2026 10:00:00 +0000\n\nHello, write to jane.doe@example.com.\n-- \nsig";
        $over = implode("\t", ['7', 'Original', 'Jane Doe <jane.doe@example.com>', 'Wed, 11 Nov 2026 10:00:00 +0000', '<orig.1@example.com>', '<root.0@example.com>', (string) strlen($raw), '6']);
        $connect = function () use ($raw, $over): Client {
            $t = new FakeTransport('200 ready (no posting)', [
                'MODE READER' => '200 ready (no posting)',
                'GROUP de.test' => '211 7 1 7 de.test',
                'OVER 7' => block('224 ok', $over),
                'OVER 1-7' => block('224 ok', $over),
                'ARTICLE 7' => block('220 7 <orig.1@example.com>', $raw),
                'OVER 999999' => '423 No such article',
                'AUTHINFO USER *' => function (string $l): string {
                    $this->authUser = substr($l, strlen('AUTHINFO USER '));
                    return '381 PASS required';
                },
                // Like INN's loopback authenticator: a valid, fresh token for the named user.
                'AUTHINFO PASS *' => fn (string $l): string => $this->innAcceptsTokens
                    && PostToken::verify(substr($l, strlen('AUTHINFO PASS ')), $this->authUser, $this->publicKey) !== null
                    ? '281 Ok' : '481 Authentication failed',
                'POST' => fn () => $this->postCommandReply,
                '.' => fn () => $this->postReply,
                'QUIT' => '205 bye',
            ]);
            $this->transports[] = $t;
            return new Client($t);
        };
        $this->app = new App(Config::fromArray($config + [
            'var_dir' => $this->var,
            'site_url' => 'https://news.example',
            'oidc_issuer' => FakeIdp::ISSUER,
            'oidc_client_id' => 'newsstand',
            'oidc_client_secret' => 's3cret',
            'post_token_key' => $keyFile,
        ]), $groups, $connect, $this->idp->http());
    }

    public function get(string $uri, string $ip = '192.0.2.7'): \Newsstand\Web\Response
    {
        return $this->keep($this->app->handleRequest(new Request('GET', $uri, $this->cookies, [], $ip, 'news.example')));
    }

    public function post(string $uri, array $fields, ?string $origin = 'https://news.example', string $ip = '192.0.2.7'): \Newsstand\Web\Response
    {
        return $this->keep($this->app->handleRequest(new Request('POST', $uri, $this->cookies, $fields, $ip, 'news.example', $origin)));
    }

    /** Starts a login; returns the authorization URL's query (state, nonce, …). */
    public function startLogin(string $next = '/g/de.test'): array
    {
        $r = $this->get('/login?next=' . rawurlencode($next));
        parse_str((string) parse_url((string) ($r->headers['Location'] ?? ''), PHP_URL_QUERY), $q);
        return $q;
    }

    /** The whole round trip through the fake login service, as $email. Returns the callback's response. */
    public function login(string $email = 'me@example.com', array $claims = []): \Newsstand\Web\Response
    {
        $q = $this->startLogin();
        $this->idp->claims = ['nonce' => $q['nonce'] ?? '', 'email' => $email] + $claims;
        return $this->get('/login/callback?code=the-code&state=' . rawurlencode($q['state'] ?? ''));
    }

    public function csrf(): string
    {
        preg_match('/name="csrf" value="([^"]+)"/', $this->get('/browse')->body, $m);
        return $m[1] ?? '';
    }

    private function keep(\Newsstand\Web\Response $r): \Newsstand\Web\Response
    {
        foreach ($r->cookies as $name => $c) {
            if ($c['maxAge'] === 0) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $c['value'];
            }
        }
        return $r;
    }
}

test('login: the central login round trip sets a session cookie, reveals addresses, makes pages private', function () {
    $w = new PostingWorld();
    $anon = $w->get('/g/de.test/7');
    ok(str_contains($anon->body, 'jane…@example.com') && !str_contains($anon->body, 'jane.doe@'), 'anonymous view obfuscated');
    eq('public, max-age=60', $anon->headers['Cache-Control']);

    $start = $w->get('/login?next=' . rawurlencode('/g/de.test'));
    eq(303, $start->status);
    ok(str_starts_with($start->headers['Location'], FakeIdp::ISSUER . 'oauth2/auth?'), 'sent to the login service');
    eq('no-store', $start->headers['Cache-Control']);
    ok(isset($w->cookies['__Host-newsstand-login']), 'flow cookie');
    eq(600, $start->cookies['__Host-newsstand-login']['maxAge']);

    $w->cookies = [];
    $r = $w->login();
    eq(303, $r->status);
    eq('/g/de.test', $r->headers['Location']);
    eq('no-store', $r->headers['Cache-Control']);
    ok(isset($w->cookies['__Host-newsstand']), 'session cookie');
    ok(!isset($w->cookies['__Host-newsstand-login']), 'flow cookie removed');
    eq('https://news.example/login/callback', $w->idp->lastTokenRequest['form']['redirect_uri']);

    $page = $w->get('/g/de.test/7');
    ok(str_contains($page->body, 'jane.doe@example.com'), 'logged-in view shows the address');
    ok(str_contains($page->body, 'Sign out'), 'account bar');
    ok(str_contains($page->body, '<a class="btn who" href="https://login.example/account" title="Signed in as me · your account" aria-label="Signed in as me. Your account">'), 'signed-in chip with the short name, linking to the station account');
    preg_match('#<header class="top">.*</header>#s', $page->body, $header);
    ok(!str_contains($header[0] ?? '', 'me@example.com'), 'never the full address in the header');
    eq('private, no-cache', $page->headers['Cache-Control']);
    ok(str_contains($w->get('/g/de.test/7/raw')->body, 'jane.doe@example.com'), 'raw view');

    $files = glob($w->var . '/sessions/*.json');
    eq(1, count($files));
    ok(!str_contains((string) file_get_contents($files[0]), 'eyJ'), 'the ID token is not stored readable');
});

test('login: forged, stale, cancelled and invalid callbacks are refused', function () {
    $w = new PostingWorld();
    eq(400, $w->get('/login/callback?code=x&state=y')->status, 'no flow cookie');
    $q = $w->startLogin();
    eq(400, $w->get('/login/callback?code=x&state=wrong')->status, 'state mismatch');
    ok(!isset($w->cookies['__Host-newsstand-login']), 'flow cookie spent');

    $q = $w->startLogin();
    $r = $w->get('/login/callback?error=access_denied&state=' . rawurlencode($q['state']));
    eq(403, $r->status, 'cancelled, or no web access');
    ok(str_contains($r->body, 'You were not signed in'));

    $q = $w->startLogin();
    $w->idp->claims = ['nonce' => 'not-the-nonce'];
    eq(502, $w->get('/login/callback?code=x&state=' . rawurlencode($q['state']))->status, 'replayed ID token (nonce)');
    eq(502, $w->login('me@example.com', ['email_verified' => false])->status, 'unverified address');
    eq(502, $w->login('not-an-address')->status, 'no usable address');
    ok(!isset($w->cookies['__Host-newsstand']), 'never logged in');

    $w2 = new PostingWorld(['oidc_services_claim' => 'nx_services']);
    eq(502, $w2->login('me@example.com', ['nx_services' => ['mail', 'news']])->status, 'service list without newsstand');
    eq(303, $w2->login('me@example.com', ['nx_services' => ['mail', 'newsstand']])->status, 'with newsstand');
    $w2->cookies = [];
    eq(502, $w2->login('me@example.com', ['nx_services' => 'newsstand'])->status, 'not a list');
    eq(502, $w2->login('other@example.com')->status, 'claim missing');

    $w3 = new PostingWorld();
    $q = $w3->startLogin('//evil.example/');
    $w3->idp->claims = ['nonce' => $q['nonce']];
    eq('/', $w3->get('/login/callback?code=x&state=' . rawurlencode($q['state']))->headers['Location'], 'open redirect');
});

test('login: unavailable without configuration; callbacks are throttled per IP', function () {
    $w = new PostingWorld(['oidc_issuer' => '']);
    $r = $w->get('/login');
    eq(503, $r->status);
    ok(str_contains($r->body, 'not available yet'));

    $w = new PostingWorld();
    for ($i = 0; $i < 20; $i++) {
        $w->login();
        $w->cookies = [];
    }
    $r = $w->login();
    eq(429, $r->status, 'the 21st callback in 10 minutes');
    ok(isset($r->headers['Retry-After']));
});

test('logout needs the CSRF token, ends the central session too; raw view needs a login', function () {
    $w = new PostingWorld();
    eq(303, $w->get('/g/de.test/7/raw')->status);
    $w->login();
    $w->post('/logout', ['csrf' => 'wrong']);
    ok(isset($w->cookies['__Host-newsstand']), 'forged logout ignored');
    $r = $w->post('/logout', ['csrf' => $w->csrf()]);
    ok(!isset($w->cookies['__Host-newsstand']), 'logged out');
    ok(str_starts_with($r->headers['Location'], FakeIdp::ISSUER . 'oauth2/sessions/logout?id_token_hint=eyJ'), $r->headers['Location']);
    ok(str_contains($r->headers['Location'], 'post_logout_redirect_uri=https%3A%2F%2Fnews.example%2F'));
    eq(303, $w->get('/g/de.test/7/raw')->status);
    ok(str_contains($w->get('/g/de.test/7')->body, 'jane…@example.com'), 'obfuscated again');
    ok(str_contains($w->get('/browse')->headers['Content-Security-Policy'], "form-action 'self' https://login.example;"), 'the logout redirect is allowed');
});

test('posting: login required, reply prefilled, article built, logged and counted', function () {
    $w = new PostingWorld();
    eq(303, $w->get('/post?group=de.test&reply=7')->status, 'anonymous compose redirects');
    $w->login();

    $form = $w->get('/post?group=de.test&reply=7');
    eq(200, $form->status);
    ok(str_contains($form->body, 'Re: Original'), 'subject');
    ok(str_contains($form->body, 'Jane Doe wrote:'), 'attribution');
    ok(str_contains($form->body, '&gt; Hello, write to jane.doe@example.com.'), 'quote');
    ok(!str_contains($form->body, 'sig'), 'signature dropped');

    $fields = ['csrf' => $w->csrf(), 'group' => 'de.test', 'reply' => '7', 'newsgroups' => 'de.test', 'followup_to' => '', 'subject' => 'Re: Original', 'body' => "Jane Doe wrote:\n> Hello\n\nHi Jane!", 'name' => 'Me Myself'];
    $r = $w->post('/post', $fields);
    eq(200, $r->status, strip_tags($r->body));
    ok(str_contains($r->body, 'Your article was sent'));
    $t = end($w->transports);
    $pass = array_values(array_filter($t->sent, static fn ($l) => str_starts_with($l, 'AUTHINFO PASS ')));
    eq(1, count($pass));
    ok(PostToken::verify(substr($pass[0], 14), 'me@example.com', $w->publicKey) !== null, 'logged in with a signed token');
    $article = implode("\n", $t->posted);
    ok(str_contains($article, 'From: Me Myself <me@example.com>'), 'From is the login address');
    ok(str_contains($article, 'References: <root.0@example.com> <orig.1@example.com>'), 'References');
    ok(str_contains($article, "\n\nJane Doe wrote:\n> Hello\n\nHi Jane!"), 'body');
    ok(!preg_match('/NNTP-Posting|X-Forwarded|192\.0\.2\.7/', $article), 'no visitor IP in the article');

    $log = (string) file_get_contents($w->var . '/log/posts.log');
    ok(preg_match("/\tme@example\.com\t192\.0\.2\.7\t<[^>]+@news\.example>\tde\.test\tsending\n/", $log) === 1, "log: $log");
    ok(str_contains($log, "\taccepted\n"), 'result logged');
    eq('Me Myself', (function () use ($w) {
        preg_match('/name="name"[^>]*value="([^"]*)"/', $w->get('/post?group=de.test')->body, $m);
        return $m[1];
    })(), 'display name remembered');
});

test('posting: limits, crosspost cap, rejected posts, CSRF', function () {
    $w = new PostingWorld();
    $w->login();
    $csrf = $w->csrf();
    $fields = ['csrf' => $csrf, 'group' => 'de.test', 'reply' => '', 'newsgroups' => 'de.test', 'followup_to' => '', 'subject' => 'Test', 'body' => 'Body', 'name' => ''];

    eq(403, $w->post('/post', ['csrf' => 'nope'] + $fields)->status, 'bad CSRF');
    eq(403, $w->post('/post', $fields, 'https://evil.example')->status, 'cross-site');
    eq(422, $w->post('/post', ['newsgroups' => 'de.test, de.mod, de.closed, x.y'] + $fields)->status, 'crosspost cap');
    $before = count($w->transports);
    eq(422, $w->post('/post', ['newsgroups' => 'de.closed'] + $fields)->status, 'no-posting group');
    eq($before, count($w->transports), 'validation errors spend no connection');

    $w->postReply = '441 Posting rejected by filter';
    $r = $w->post('/post', $fields);
    eq(422, $r->status);
    ok(str_contains($r->body, 'Posting rejected by filter') && str_contains($r->body, '>Body</textarea>'), 'reason shown, text kept');
    ok(str_contains((string) file_get_contents($w->var . '/log/posts.log'), "rejected: 441 Posting rejected by filter"));

    $w->postReply = '240 ok';
    for ($i = 0; $i < 4; $i++) {
        eq(200, $w->post('/post', $fields)->status, "post $i");
    }
    $r = $w->post('/post', $fields);
    eq(429, $r->status, 'sixth post in 10 minutes (the rejected one counts)');
    ok(str_contains($r->body, '>Body</textarea>'), 'text kept');
});

test('posting: a token INN refuses (account disabled or without web access) logs the user out but keeps the text', function () {
    $w = new PostingWorld();
    $w->login();
    $csrf = $w->csrf();
    $w->innAcceptsTokens = false;
    $r = $w->post('/post', ['csrf' => $csrf, 'group' => 'de.test', 'reply' => '', 'newsgroups' => 'de.test', 'followup_to' => '', 'subject' => 'S', 'body' => 'Keep me', 'name' => '']);
    eq(403, $r->status);
    ok(str_contains($r->body, 'Keep me') && str_contains($r->body, 'may no longer have access'));
    ok(!isset($w->cookies['__Host-newsstand']), 'logged out');
    ok(!file_exists($w->var . '/log/posts.log'), 'nothing logged: nothing was sent');
});

test('posting: without a signing key nothing is sent and the user is told', function () {
    $w = new PostingWorld(['post_token_key' => tempDir() . '/missing.key']);
    $w->login();
    $r = $w->post('/post', ['csrf' => $w->csrf(), 'group' => 'de.test', 'reply' => '', 'newsgroups' => 'de.test', 'followup_to' => '', 'subject' => 'S', 'body' => 'Keep me', 'name' => '']);
    eq(500, $r->status);
    ok(str_contains($r->body, 'Nothing was posted') && str_contains($r->body, 'Keep me'));
});

test('review fixes: encoded-word spoofing, IPv4-mapped keys, atomic take and release', function () {
    $lines = Composer::build('me@example.com', '=?UTF-8?B?QWRtaW4gPGJvc3NAZXhhbXBsZS5vcmc+?=', ['de.test'], '=?x?Q?y?=', 'b', '<x@y>');
    $headers = \Newsstand\Mime\Headers::parse(implode("\n", array_slice($lines, 0, (int) array_search('', $lines, true))));
    $decoded = $headers->decoded('From');
    eq('=?x?Q?y?=', $headers->decoded('Subject'), 'subject decodes to the literal text');
    eq('=?UTF-8?B?QWRtaW4gPGJvc3NAZXhhbXBsZS5vcmc+?= <me@example.com>', $decoded, 'decodes to the literal text');

    eq('ip:192.0.2.1', Throttle::ipKey('::ffff:192.0.2.1'));
    ok(Throttle::ipKey('::ffff:192.0.2.1') !== Throttle::ipKey('::ffff:198.51.100.1'));

    $t = new Throttle(tempDir());
    eq(0, $t->take('k', [60 => 2], 1000));
    eq(0, $t->take('k', [60 => 2], 1001));
    eq(58, $t->take('k', [60 => 2], 1002), 'third take refused');
    eq(2, $t->count('k', 60, 1002), 'a refused take records nothing');
    $t->release('k', 1001);
    eq(0, $t->take('k', [60 => 2], 1002), 'room again after release');
});

test('login log: successes and failures with the visitor IP, never tokens', function () {
    $w = new PostingWorld();
    $q = $w->startLogin();
    $w->get('/login/callback?error=access_denied&state=' . rawurlencode($q['state']));
    eq(303, $w->login()->status);
    $log = (string) file_get_contents($w->var . '/log/logins.log');
    ok(preg_match("/^\\d{4}-\\d\\d-\\d\\dT[\\d:]{8}Z\t\t192\\.0\\.2\\.7\tfailed: access_denied\n/", $log) === 1, $log);
    ok(str_contains($log, "\tme@example.com\t192.0.2.7\tok\n"), $log);
    ok(!str_contains($log, 'eyJ') && !str_contains($log, 'the-code'), 'no tokens or codes');
});

test('posting: an account INN will not let post gets a clear message and keeps its post budget', function () {
    $w = new PostingWorld();
    $w->login();
    $w->postCommandReply = '480 Posting not allowed';
    $fields = ['csrf' => $w->csrf(), 'group' => 'de.test', 'reply' => '', 'newsgroups' => 'de.test', 'followup_to' => '', 'subject' => 'Test', 'body' => 'Body', 'name' => ''];
    for ($i = 0; $i < 6; $i++) {
        $r = $w->post('/post', $fields);
        eq(403, $r->status, "attempt $i is refused, not throttled");
    }
    ok(str_contains($r->body, 'not allowed to post from the website') && str_contains($r->body, '>Body</textarea>'), 'message, text kept');
    eq(null, end($w->transports)->posted, 'no article text sent');
    ok(str_contains((string) file_get_contents($w->var . '/log/posts.log'), 'rejected: 480 Posting not allowed'));
});

test('account bar links the account portal only when configured', function () {
    $w = new PostingWorld();
    $w->login();
    ok(!str_contains($w->get('/browse')->body, 'Account and password'));
    $w = new PostingWorld(['account_portal_url' => 'https://portal.example/users/']);
    ok(!str_contains($w->get('/browse')->body, 'Account and password'), 'not for anonymous visitors');
    $w->login();
    ok(str_contains($w->get('/browse')->body, '<a class="portal small" href="https://portal.example/users/" rel="noopener">Account and password</a>'));
});

test('every reader page links the legal notice and the privacy notice', function () {
    $body = (new PostingWorld())->get('/')->body;
    ok(str_contains($body, '<a href="https://NetWorkXXIII.de/imprint/">Legal notice</a>'), 'legal notice');
    ok(str_contains($body, '<a href="https://NetWorkXXIII.de/privacy/#dienst-usenet">Privacy</a>'), 'privacy');
});

test('login: the address is lower-cased, so the From matches the account', function () {
    $w = new PostingWorld();
    eq(303, $w->login('Me@Example.COM')->status);
    $fields = ['csrf' => $w->csrf(), 'group' => 'de.test', 'reply' => '', 'newsgroups' => 'de.test', 'followup_to' => '', 'subject' => 'Test', 'body' => 'Body', 'name' => 'Me'];
    eq(200, $w->post('/post', $fields)->status);
    ok(in_array('AUTHINFO USER me@example.com', end($w->transports)->sent, true), 'INN gets the lower-case name');
    ok(in_array('From: Me <me@example.com>', end($w->transports)->posted, true), 'From');
});

test('the login problem page links the privacy notice', function () {
    $body = (new PostingWorld())->get('/login/callback')->body;
    eq(2, substr_count($body, 'href="https://NetWorkXXIII.de/privacy/#dienst-usenet"'), 'page and footer');
    ok(str_contains($body, 'Newsstand never sees your password'));
});

test('signed-in chip: the display name the user posts under, else the address up to the @', function () {
    $w = new PostingWorld();
    $w->login('Jane.Roe@example.org');
    ok(str_contains($w->get('/browse')->body, '<span class="who-name">jane.roe</span>'), 'address up to the @');
    $w->post('/post', ['csrf' => $w->csrf(), 'group' => 'de.test', 'newsgroups' => 'de.test', 'subject' => 'Hi', 'body' => 'Hello', 'name' => 'Jane <Roe> & Co']);
    $body = $w->get('/browse')->body;
    ok(str_contains($body, '<span class="who-name">Jane &lt;Roe&gt; &amp; Co</span>'), 'the display name, escaped');
    ok(str_contains($body, 'aria-label="Signed in as Jane &lt;Roe&gt; &amp; Co. Your account"'));
});

test('no dead ends: Cancel, the posted page and error pages always offer a way on', function () {
    $w = new PostingWorld();
    $w->login();
    $body = $w->get('/post?group=de.test&reply=7')->body;
    ok(str_contains($body, '<a class="btn" href="/g/de.test/7">Cancel</a>'), 'reply: Cancel goes back to the article');
    ok(str_contains($w->get('/post?group=de.test')->body, '<a class="btn" href="/g/de.test">Cancel</a>'), 'new thread: back to the group');

    $r = $w->post('/post', ['csrf' => $w->csrf(), 'group' => 'de.test', 'reply' => '7', 'newsgroups' => 'de.test', 'subject' => 'Re: Original', 'body' => 'Yes.', 'name' => '']);
    ok(str_contains($r->body, '<a class="btn primary" href="/g/de.test/7">Back to the thread</a>'), 'posted reply: back to the thread');
    ok(str_contains($r->body, 'href="/g/de.test">Go to de.test'));

    $body = $w->get('/g/de.test/5')->body; // the fake news server does not answer for this one
    ok(str_contains($body, 'href="/g/de.test">Back to de.test</a>'), 'article error: back to its group');
    ok(str_contains($body, 'href="/">News front page</a>') && str_contains($body, 'href="/browse">Newsgroup list</a>'));
    $body = $w->get('/nowhere')->body;
    ok(!str_contains($body, 'Try again') && str_contains($body, 'href="/">Back to News</a>'), 'a 404 offers no retry, but the way home');
    ok(!str_contains($w->get('/g/no.such.group/1')->body, 'Back to no.such.group'), 'no way back to a group that does not exist');
});

test('no dead ends: a temporary failure offers Try again; an unexpected error still renders the error page', function () {
    $var = tempDir();
    $groups = new \Newsstand\Groups\GroupCache($var . '/cache');
    $groups->store(['de.test' => [7, 1, 'y', 'Testing', 0]], time());
    $make = fn (\Closure $connect) => new \Newsstand\Web\App(\Newsstand\Config::fromArray(['var_dir' => $var, 'site_url' => 'https://news.example']), $groups, $connect);

    $app = $make(function (): never { throw new \Newsstand\Nntp\NntpException('down'); });
    $r = $app->handle('GET', '/g/de.test?before=5');
    eq(503, $r->status);
    ok(str_contains($r->body, '<a class="btn primary" href="/g/de.test?before=5">Try again</a>'), 'Try again, same page');

    $app = $make(function (): never { throw new \LogicException('a bug'); });
    $r = $app->handle('GET', '/g/de.test');
    eq(500, $r->status);
    ok(str_contains($r->body, 'Something went wrong') && str_contains($r->body, 'href="/">News front page</a>'), 'error page, not a bare 500');
    eq('no-store', $r->headers['Cache-Control']);
});

test('anonymous crowds: longer cache for them, and a share of the budget only signed-in readers can use', function () {
    $w = new PostingWorld(['nntp_budget_burst' => 5, 'nntp_budget_reserved' => 3, 'nntp_budget_per_minute' => 1,
        'cache_fresh_overview' => -1, 'cache_fresh_overview_anonymous' => 600]);
    eq(200, $w->get('/g/de.test')->status);
    eq(200, $w->get('/g/de.test/7')->status);
    eq(2, count($w->transports), 'two tokens taken, three left: the reserve');
    $again = $w->get('/g/de.test');
    eq(200, $again->status);
    ok(!str_contains($again->body, 'saved copy'), 'within the anonymous freshness: a normal page');
    eq(2, count($w->transports), 'served from the cache');
    $busy = $w->get('/g/de.test/6');
    eq(503, $busy->status);
    ok(str_contains($busy->body, 'Busy right now') && str_contains($busy->body, 'sign in'), 'anonymous readers are told signing in helps');
    eq(2, count($w->transports), 'the reserve is not touched');
    $w->login();
    $mine = $w->get('/g/de.test');
    eq(200, $mine->status);
    eq(3, count($w->transports), 'a signed-in reader gets a fresh list from the reserve');
    ok(!str_contains($mine->body, 'saved copy'));
});

test('budget stats: hourly numbers per kind, signed in or not, nothing else', function () {
    $w = new PostingWorld(['nntp_budget_burst' => 5, 'nntp_budget_reserved' => 3, 'nntp_budget_per_minute' => 1,
        'cache_fresh_overview' => -1, 'cache_fresh_overview_anonymous' => 600]);
    $w->get('/g/de.test');       // taken
    $w->get('/g/de.test');       // hit
    $w->get('/g/de.test/7');     // taken
    $w->get('/g/de.test/7');     // hit (rendered page)
    $w->get('/g/de.test/6');     // busy
    $w->login();
    $w->get('/g/de.test');       // signed: taken
    $hours = (new \Newsstand\Nntp\BudgetStats($w->var . '/budget-stats'))->hours(1);
    $row = array_values($hours)[0];
    eq(['hit' => 2, 'taken' => 2, 'stale' => 0, 'busy' => 1, 'down' => 0], $row['anon']);
    eq(['hit' => 0, 'taken' => 1, 'stale' => 0, 'busy' => 0, 'down' => 0], $row['signed']);
    $raw = (string) file_get_contents(glob($w->var . '/budget-stats/*.json')[0]);
    ok(!str_contains($raw, '192.0.2') && !str_contains($raw, 'example') && !str_contains($raw, 'de.test'), 'numbers only');
});

test('budget stats: files older than 14 days are deleted when a new day starts', function () {
    $dir = tempDir();
    $s = new \Newsstand\Nntp\BudgetStats($dir);
    $day = 86400;
    $t0 = 1_800_000_000;
    $s->count(false, 'hit', $t0);
    $s->count(false, 'nonsense', $t0);
    $s->count(true, 'busy', $t0 + 3600);
    $hours = $s->hours(2, $t0 + 3600);
    eq(1, array_values($hours)[0]['anon']['hit'] + array_values($hours)[1]['anon']['hit']);
    $s->count(false, 'hit', $t0 + 15 * $day);
    eq(1, count(glob("$dir/*.json")), 'the old day is gone');
});

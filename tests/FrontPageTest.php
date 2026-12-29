<?php

declare(strict_types=1);

// The front page is status/index.html with the reader section added (PostingWorld is in PostingTest.php).

test('front page: status page heading, then the reader section, then the status blocks', function () {
    $r = (new PostingWorld())->get('/');
    eq(200, $r->status);
    $b = $r->body;
    $title = strpos($b, '<h1 id="title">News.<wbr>NETWORKXXIII.de</h1>');
    $read = strpos($b, 'id="read"');
    $status = strpos($b, 'id="status"');
    $peering = strpos($b, 'id="peering"');
    ok($title !== false && $read !== false && $status !== false && $peering !== false, 'all parts present');
    ok($title < $read && $read < $status && $status < $peering, 'in order');
    ok(!str_contains($b, 'back in the shipyard'), 'the offline sentence is replaced');
    ok(str_contains($b, 'Or read right here in your browser'), 'by the online one');
    ok(str_contains($b, 'action="/search"') && str_contains($b, 'href="/browse"'), 'search and browse');
    eq(1, substr_count($b, '<main id="main">'), 'one main');
    eq(1, substr_count($b, '<footer>'), 'one footer (the reader layout)');
    ok(str_contains($b, '<body data-src="/status/data/">') && preg_match('#<script src="/status\.js\?v=[0-9a-f]{10}" defer></script>#', $b) === 1, 'status.js and its data path');
});

test('front page: only it may run scripts and fetch; reader pages keep a script-free CSP', function () {
    $w = new PostingWorld();
    $csp = $w->get('/')->headers['Content-Security-Policy'];
    ok(str_contains($csp, "script-src 'self'") && str_contains($csp, "connect-src 'self'"), $csp);
    ok(!str_contains($csp, 'unsafe'), 'no unsafe-inline or unsafe-eval');
    foreach (['/browse', '/search', '/g/de.test', '/login'] as $path) {
        $other = $w->get($path)->headers['Content-Security-Policy'];
        ok(!str_contains($other, 'script-src') && !str_contains($other, 'connect-src'), "$path: $other");
    }
});

test('front page: status.css and status.js are served from status/, data only when configured', function () {
    $w = new PostingWorld();
    $css = $w->get('/status.css');
    eq(200, $css->status);
    eq('text/css; charset=utf-8', $css->headers['Content-Type']);
    eq((string) file_get_contents(dirname(__DIR__) . '/status/status.css'), $css->body);
    eq('text/javascript; charset=utf-8', $w->get('/status.js')->headers['Content-Type']);
    eq((string) file_get_contents(dirname(__DIR__) . '/status/console.css'), $w->get('/console.css')->body, 'the console look');
    eq(404, $w->get('/status/data/usenet.json')->status, 'no data path configured (Apache serves it on the server)');

    $w = new PostingWorld(['status_data_dir' => dirname(__DIR__) . '/tests/fixtures/status']);
    $json = $w->get('/status/data/usenet.json');
    eq(200, $json->status);
    eq('application/json; charset=utf-8', $json->headers['Content-Type']);
    ok(is_array(json_decode($json->body, true)), 'valid JSON');
    eq(200, $w->get('/status/data/inn_status.txt')->status);
    foreach (['../config.local.php', '..%2Fsrc%2FConfig.php', 'usenet.php', '.json', 'a/b.json'] as $bad) {
        eq(404, $w->get('/status/data/' . $bad)->status, $bad);
    }
});

test('front page: the reader links point at /browse, not at the status page', function () {
    $w = new PostingWorld();
    foreach (['/g/de.test' => 'group', '/g/de.test/7' => 'article', '/browse/de' => 'hierarchy'] as $uri => $what) {
        preg_match('#<nav class="crumbs".*?</nav>#s', $w->get($uri)->body, $m);
        ok(preg_match('#^<nav[^>]*>\s*<a href="/">News</a>\s*<span aria-hidden="true">›</span>\s*<a href="/browse">Groups</a>#', $m[0] ?? '') === 1, "$what breadcrumb: News › Groups");
    }
    ok(str_contains($w->get('/g/no.such.group')->body, 'href="/browse">Newsgroup list'), 'error page');
    $nav = $w->get('/browse')->body;
    ok(str_contains($nav, '<a href="/browse">Groups</a>') && str_contains($nav, '<a href="/#status">Status</a>'), 'navigation');
});

test('front page: status/index.html still has the markers the front page splits on', function () {
    // If this fails, status/index.html changed shape: adjust App::statusParts() together with it.
    $html = (string) file_get_contents(dirname(__DIR__) . '/status/index.html');
    ok(str_contains($html, '<main id="main">') && str_contains($html, '</main>'), 'main');
    ok(str_contains($html, '<section class="wrap console" id="status"'), 'status section');
    ok(str_contains($html, 'The web reader is back in the shipyard for now.'), 'the offline sentence (replaced on the front page)');
});

test('sitemap: front page, group list and the larger top hierarchies, from the group cache; robots.txt points at it', function () {
    $w = new PostingWorld();
    $g = static fn (): array => [1, 1, 'y', '', 0];
    $list = ['de.rec.x' => $g(), 'alt.one' => $g(), 'alt.two' => $g()];
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $c) {
        $list["de.comp.$c"] = $g();
        $list["de.comp.lang.php.$c"] = $g();
    }
    (new \Newsstand\Groups\GroupCache($w->var . '/cache'))->store($list, time());
    $r = $w->get('/sitemap.xml');
    eq(200, $r->status);
    eq('application/xml; charset=utf-8', $r->headers['Content-Type']);
    $xml = simplexml_load_string($r->body);
    ok($xml !== false, 'well-formed XML');
    $locs = [];
    foreach ($xml->url as $u) {
        $locs[] = (string) $u->loc;
    }
    // de.comp.lang is too deep; de.rec and alt have fewer than 5 groups.
    eq(['https://news.example/', 'https://news.example/browse', 'https://news.example/browse/de', 'https://news.example/browse/de.comp'], $locs);
    ok(!str_contains($r->body, '/g/'), 'no group or article pages');
    ok(str_contains($r->body, '<lastmod>' . gmdate('Y-m-d') . '</lastmod>'), 'lastmod from the group cache');
    eq($r->body, $w->get('/sitemap.xml')->body, 'served from the cached copy');
    ok(count(glob($w->var . '/cache/sitemap-*.xml')) === 1, 'one cached sitemap per build');
    eq(0, count($w->transports), 'no connection to the news server');
    $robots = (string) file_get_contents(dirname(__DIR__) . '/public/robots.txt');
    ok(str_contains($robots, "\nSitemap: https://news.networkxxiii.de/sitemap.xml\n"));
    ok(str_contains($robots, "Disallow: /login\n") && str_contains($robots, "Disallow: /search\n"), 'Disallow rules kept');
});

test('robots.txt: AI crawlers are shut out completely, search engines keep the general rules', function () {
    // Group the file the way crawlers do: consecutive User-agent lines share the rules after them.
    $groups = [];
    $agents = [];
    $inRules = false;
    foreach (file(dirname(__DIR__) . '/public/robots.txt', FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim(preg_replace('/#.*/', '', $line));
        if (!preg_match('/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m)) {
            continue;
        }
        if (strcasecmp($m[1], 'User-agent') === 0) {
            if ($inRules) {
                $agents = [];
                $inRules = false;
            }
            $agents[] = strtolower($m[2]);
            $groups[strtolower($m[2])] = [];
        } elseif (strcasecmp($m[1], 'Disallow') === 0) {
            $inRules = true;
            foreach ($agents as $a) {
                $groups[$a][] = $m[2];
            }
        }
    }
    $ai = ['ClaudeBot', 'anthropic-ai', 'Claude-Web', 'GPTBot', 'ChatGPT-User', 'OAI-SearchBot', 'meta-externalagent',
        'meta-externalfetcher', 'FacebookBot', 'Google-Extended', 'Applebot-Extended', 'CCBot', 'Bytespider',
        'PerplexityBot', 'Amazonbot', 'cohere-ai', 'Diffbot', 'ImagesiftBot', 'Omgilibot', 'Timpibot'];
    foreach ($ai as $bot) {
        eq(['/'], $groups[strtolower($bot)] ?? null, $bot . ' is disallowed everywhere');
    }
    ok(!isset($groups['googlebot']) && !isset($groups['bingbot']), 'search engines have no group of their own');
    ok(!in_array('/', $groups['*'], true), 'the general group does not shut everyone out');
});

test('sitemap: a cached copy from an older selection is not served', function () {
    $w = new PostingWorld();
    $meta = (new \Newsstand\Groups\GroupCache($w->var . '/cache'))->meta();
    file_put_contents($w->var . '/cache/sitemap-' . $meta['build'] . '.xml', 'stale');
    $r = $w->get('/sitemap.xml');
    ok(str_starts_with($r->body, '<?xml'), 'rebuilt');
    eq([], glob($w->var . '/cache/sitemap-' . $meta['build'] . '.xml'), 'old copy removed');
});

test('404: the station\'s curse and Kosh quote, a plain reason when known, no other error gets it', function () {
    $w = new PostingWorld();
    $r = $w->get('/nothing/here');
    $body = $r->body;
    eq(404, $r->status);
    eq('no-store', $r->headers['Cache-Control']);
    ok(str_contains($body, '<title>Not found · News · NETWORK XXIII</title>'), 'title');
    ok(str_contains($body, 'Error 404 · News</div>'), 'eyebrow');
    ok(preg_match('#<h1 class="curse">(Frell|Dren|Yotz|Hezmana)\.</h1>#', $body) === 1, 'curse');
    ok(str_contains($body, 'That page starbursted without us. Nothing on News answers at this address.'), 'lead');
    ok(preg_match('#<blockquote class="kosh"><p>“[^”]+”</p><cite>— Kosh</cite>#', $body) === 1, 'quote');
    ok(str_contains($body, 'href="/">Back to News</a>') && str_contains($body, 'href="https://NetWorkXXIII.de/">The programme guide</a>'), 'buttons');
    ok(!str_contains($body, 'class="reason"'), 'nothing more is known');

    // A known reason stays, with the next step.
    $body = $w->get('/g/no.such.group')->body;
    ok(str_contains($body, 'class="curse"') && str_contains($body, 'There is no newsgroup by that name on this server.'), 'reason');
    ok(str_contains($body, '<a href="/browse">Newsgroup list</a>'), 'group list');
    $r = $w->get('/g/de.test/999999');
    eq(404, $r->status);
    ok(str_contains($r->body, 'That article is not (or no longer) on this server.') && str_contains($r->body, 'href="/g/de.test">Back to de.test</a>'), 'back to the group');
});

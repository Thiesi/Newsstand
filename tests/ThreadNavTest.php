<?php

declare(strict_types=1);

use Newsstand\Config;
use Newsstand\Groups\GroupCache;
use Newsstand\Nntp\Client;
use Newsstand\Nntp\OverviewEntry;
use Newsstand\Threads\ThreadNav;
use Newsstand\Web\App;

/*
 * Thread navigation on the article page: first, previous, next and last message of the thread, in the
 * order of the thread list.
 */

function navEntry(int $n, string $id, array $refs = []): OverviewEntry
{
    return new OverviewEntry($n, "Subject $n", 'A <a@example.com>', 'Wed, 11 Nov 2026 20:00:00 +0000', $id, $refs, 100, 3);
}

test('thread nav: reading order is the thread list order, depth first', function () {
    $entries = [
        navEntry(150, '<r@example.com>'),
        navEntry(160, '<o@example.com>'),
        navEntry(199, '<a@example.com>', ['<r@example.com>']),
        navEntry(205, '<b@example.com>', ['<r@example.com>', '<a@example.com>']),
        navEntry(230, '<c@example.com>', ['<r@example.com>']),
    ];
    $nav = static fn (int $n): ?array => ($r = ThreadNav::find($entries, $n)) === null ? null : array_diff_key($r, ['root' => 1]);
    eq(['position' => 2, 'count' => 4, 'first' => 150, 'prev' => 150, 'next' => 205, 'last' => 230, 'complete' => true, 'order' => [150, 199, 205, 230]], $nav(199));
    eq(['position' => 3, 'count' => 4, 'first' => 150, 'prev' => 199, 'next' => 230, 'last' => 230, 'complete' => true, 'order' => [150, 199, 205, 230]], $nav(205), 'a reply to a reply comes before the next reply to the root');
    eq(150, ThreadNav::find($entries, 205)['root']->entry->number, 'the root node, for the tree');
    eq(null, ThreadNav::find($entries, 999), 'not among the entries');
    eq(1, ThreadNav::find($entries, 160)['count'], 'a lone article is a thread of one');
    // Without the root, the thread starts at its earliest known reply and is marked incomplete.
    $nav = ThreadNav::find(array_slice($entries, 1), 205);
    eq([1, 3, false], [$nav['first'] === 199 ? 1 : 0, $nav['count'], $nav['complete']]);
});

/** A fake server for de.thread whose articles can grow. @param array<int, array{0: string, 1: list<string>}> $articles */
function threadApp(string $var, int &$connections, array &$articles, array $config = []): App
{
    $connect = function () use (&$connections, &$articles): Client {
        $connections++;
        $line = static fn (int $n) => implode("\t", [(string) $n, "Subject $n", 'A <a@example.com>', 'Wed, 11 Nov 2026 20:00:00 +0000', $articles[$n][0], implode(' ', $articles[$n][1]), '100', '3']);
        return new Client(new FakeTransport('200 ready (no posting)', [
            'MODE READER' => '200 ready (no posting)',
            'GROUP de.thread' => function () use (&$articles): string {
                $nums = array_keys($articles);
                return sprintf('211 %d %d %d de.thread', count($nums), min($nums), max($nums));
            },
            'OVER *' => function (string $l) use (&$articles, $line): string {
                [$lo, $hi] = array_map('intval', explode('-', substr($l, 5)) + [1 => substr($l, 5)]);
                $rows = array_map($line, array_values(array_filter(array_keys($articles), fn ($n) => $n >= $lo && $n <= $hi)));
                return $rows === [] ? '423 No articles in that range' : block('224 ok', implode("\n", $rows));
            },
            'ARTICLE *' => function (string $l) use (&$articles): string {
                $n = (int) substr($l, 8);
                return block("220 $n {$articles[$n][0]}", "Subject: Subject $n\nFrom: A <a@example.com>\nMessage-ID: {$articles[$n][0]}\n\nBody $n.");
            },
            'QUIT' => '205 bye',
        ]));
    };
    return new App(Config::fromArray(['var_dir' => $var] + $config), new GroupCache($var . '/none'), $connect);
}

function threadArticles(): array
{
    return [
        150 => ['<r@example.com>', []],
        160 => ['<o@example.com>', []],
        199 => ['<a@example.com>', ['<r@example.com>']],
        205 => ['<b@example.com>', ['<r@example.com>', '<a@example.com>']],
        230 => ['<c@example.com>', ['<r@example.com>']],
    ];
}

test('article page: thread links above and below, across blocks, within the page\'s one connection', function () {
    $n = 0;
    $articles = threadArticles();
    $app = threadApp(tempDir(), $n, $articles);
    $r = $app->handle('GET', '/g/de.thread/199');
    eq(200, $r->status);
    eq(1, $n, 'thread blocks and the article share one connection');
    eq(2, substr_count($r->body, 'Message 2 of 4 in this thread'), 'above the headers and after the article');
    ok(str_contains($r->body, '<a class="btn" href="/g/de.thread/150" title="First message in this thread (key F)" data-key="f">'));
    ok(str_contains($r->body, 'href="/g/de.thread/150" title="Previous message in this thread (key P)" rel="prev" data-key="p"'));
    ok(str_contains($r->body, 'href="/g/de.thread/205" title="Next message in this thread (key N)" rel="next" data-key="n"'));
    ok(str_contains($r->body, 'href="/g/de.thread/230" title="Last message in this thread (key L)" data-key="l"'));
    eq(1, substr_count($r->body, 'data-key="n"'), 'one link per key: the bar after the article has none');
    ok(str_contains($r->body, 'href="/g/de.thread/205" title="Next message in this thread (key N)" rel="next">'), 'the second bar links without a key');

    $first = $app->handle('GET', '/g/de.thread/150');
    eq(2, $n, 'the blocks come from the cache');
    ok(str_contains($first->body, '<span class="btn" aria-disabled="true" title="First message in this thread">'), 'no link to itself');
    ok(str_contains($first->body, '<span class="btn" aria-disabled="true" title="Previous message in this thread">'));
    ok(str_contains($first->body, 'href="/g/de.thread/199" title="Next message in this thread (key N)" rel="next"'));

    $alone = $app->handle('GET', '/g/de.thread/160');
    eq(200, $alone->status);
    ok(!str_contains($alone->body, 'thread-nav'), 'no thread bar for a thread of one');
});

test('article page: a new reply shows in the thread links of the cached anonymous page', function () {
    $n = 0;
    $articles = threadArticles();
    $app = threadApp(tempDir(), $n, $articles, ['cache_fresh_overview' => -1, 'cache_fresh_overview_anonymous' => -1]);
    ok(str_contains($app->handle('GET', '/g/de.thread/199')->body, 'Message 2 of 4'));
    $articles[240] = ['<d@example.com>', ['<r@example.com>']];
    $r = $app->handle('GET', '/g/de.thread/199');
    ok(str_contains($r->body, 'Message 2 of 5') && str_contains($r->body, 'href="/g/de.thread/240" title="Last message'), 'new last message');
    ok(str_contains($r->body, '5 messages'), 'and in the tree');
});

test('article page: without a connection the thread links use old copies, or are left out', function () {
    $n = 0;
    $articles = threadArticles();
    $config = ['nntp_budget_burst' => 1, 'nntp_budget_per_minute' => 1, 'cache_fresh_overview' => -1, 'cache_fresh_overview_anonymous' => -1];
    $var = tempDir();
    $app = threadApp($var, $n, $articles, $config);
    eq(200, $app->handle('GET', '/g/de.thread/199')->status);  // the only token
    $r = $app->handle('GET', '/g/de.thread/199');               // open block stale, no token: old copy
    eq(200, $r->status);
    ok(str_contains($r->body, 'Message 2 of 4'));
    eq(1, $n);
    // The thread blocks gone and no token: the page is still shown, without the bar.
    foreach (glob("$var/nntp-cache/*/*") as $file) {
        $raw = (string) file_get_contents($file);
        if (str_contains($raw, "thread\0de.thread")) {
            unlink($file);
        }
    }
    $r = $app->handle('GET', '/g/de.thread/199');
    eq(200, $r->status, 'the article itself is still cached');
    ok(!str_contains($r->body, 'thread-nav'), 'no thread bar rather than no page');
    eq(1, $n, 'no connection without a token');
});

test('article page: the whole thread as a tree, the current message marked, closed when long', function () {
    $n = 0;
    $articles = threadArticles();
    $app = threadApp(tempDir(), $n, $articles);
    $r = $app->handle('GET', '/g/de.thread/205');
    ok(str_contains($r->body, '<details class="thread-tree" open>'), 'open for a short thread');
    ok(str_contains($r->body, '· 4 messages'));
    ok(str_contains($r->body, '<span class="subj current" aria-current="page">Subject 205</span>'), 'the current message is marked, not linked');
    foreach ([150, 199, 230] as $other) {
        ok(str_contains($r->body, '<a class="subj" href="/g/de.thread/' . $other . '">Subject ' . $other . '</a>'), "links $other");
    }
    ok(!str_contains($r->body, 'Subject 160'), 'other threads are left out');
    ok(strpos($r->body, 'Subject 199</a>') < strpos($r->body, 'Subject 205</span>') && strpos($r->body, 'Subject 205</span>') < strpos($r->body, 'Subject 230</a>'), 'thread order');

    for ($i = 300; $i < 330; $i++) {
        $articles[$i] = ["<m$i@example.com>", ['<r@example.com>']];
    }
    $app = threadApp(tempDir(), $n, $articles);
    $long = $app->handle('GET', '/g/de.thread/205');
    ok(str_contains($long->body, '<details class="thread-tree">') && str_contains($long->body, '· 34 messages'), 'closed for a long thread');
});

test('article page: keyboard shortcuts through reader.js, allowed by the CSP of article pages only', function () {
    $n = 0;
    $articles = threadArticles();
    $app = threadApp(tempDir(), $n, $articles, ['site_url' => 'https://news.example']);
    foreach ([1, 2] as $round) { // rendered, then from the page cache
        $r = $app->handle('GET', '/g/de.thread/199');
        ok(preg_match('#<script src="/reader\.js\?v=[0-9a-f]+" defer></script>#', $r->body) === 1, "script tag ($round)");
        ok(str_contains($r->headers['Content-Security-Policy'], "script-src 'self';"), "CSP allows own scripts ($round)");
        ok(!str_contains($r->headers['Content-Security-Policy'], 'connect-src'), 'but no fetching');
    }
    ok(str_contains($r->body, 'data-key="u"'), 'up to the group');
    $group = $app->handle('GET', '/g/de.thread');
    ok(!str_contains($group->body, 'reader.js') && !str_contains($group->headers['Content-Security-Policy'], 'script-src'), 'other reader pages run no script');
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/reader.js');
    ok(!str_contains($js, 'fetch') && !str_contains($js, 'XMLHttpRequest') && !str_contains($js, 'localStorage') && !str_contains($js, 'cookie'), 'reader.js only follows links');
});

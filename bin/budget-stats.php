<?php

declare(strict_types=1);

/*
 * Prints how reading pages were served, per hour (UTC), for readers who are not signed in ("anon") and
 * those who are ("signed"): from the cache, with a new news-server connection, as an old copy, or with
 * "Busy right now" / "News server unavailable". Run as the web user, with the same NEWSSTAND_CONFIG as
 * the pool:
 *
 *   php bin/budget-stats.php [--hours=24]
 *
 * Reads var/budget-stats/ only; no connection to the news server. The files hold numbers only.
 */

use Newsstand\Config;
use Newsstand\Nntp\BudgetStats;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$opts = getopt('', ['hours:']);
$hours = max(1, min(BudgetStats::KEEP_DAYS * 24, (int) ($opts['hours'] ?? 24)));
$config = Config::load();
$stats = new BudgetStats($config->string('var_dir') . '/budget-stats');

$kinds = BudgetStats::KINDS;
printf("%-13s  %-6s %s  %6s\n", 'hour (UTC)', '', implode(' ', array_map(fn ($k) => sprintf('%6s', $k), $kinds)), 'busy%');
$sum = [];
foreach ($stats->hours($hours) as $hour => $row) {
    foreach (['anon', 'signed'] as $i => $who) {
        $c = $row[$who];
        foreach ($kinds as $k) {
            $sum[$who][$k] = ($sum[$who][$k] ?? 0) + $c[$k];
        }
        $total = array_sum($c);
        printf("%-13s  %-6s %s  %6s\n", $i === 0 ? $hour : '', $who, implode(' ', array_map(fn ($k) => sprintf('%6d', $c[$k]), $kinds)),
            $total > 0 ? sprintf('%.0f%%', 100 * ($c['busy'] + $c['down']) / $total) : '–');
    }
}
foreach (['anon', 'signed'] as $i => $who) {
    $total = array_sum($sum[$who]);
    printf("%-13s  %-6s %s  %6s\n", $i === 0 ? 'total' : '', $who, implode(' ', array_map(fn ($k) => sprintf('%6d', $sum[$who][$k]), $kinds)),
        $total > 0 ? sprintf('%.0f%%', 100 * ($sum[$who]['busy'] + $sum[$who]['down']) / $total) : '–');
}

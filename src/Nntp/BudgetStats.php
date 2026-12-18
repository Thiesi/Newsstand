<?php

declare(strict_types=1);

namespace Newsstand\Nntp;

/**
 * Hourly counts of how reading pages were served, for readers who are signed in and those who are not:
 * from the cache ("hit"), with a new news-server connection ("taken"), as an old copy because no
 * connection was possible ("stale"), or not at all because the budget was empty ("busy") or the server
 * did not answer ("down").
 *
 * Only numbers: no addresses, cookies, accounts or URLs. One JSON file per UTC day, kept for 14 days.
 * Counting is best effort and never breaks a page. bin/budget-stats.php prints the table.
 */
final class BudgetStats
{
    public const KINDS = ['hit', 'taken', 'stale', 'busy', 'down'];
    public const KEEP_DAYS = 14;

    public function __construct(private readonly string $dir)
    {
    }

    public function count(bool $signedIn, string $kind, ?int $now = null): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            return;
        }
        $now ??= time();
        $file = $this->dir . '/' . gmdate('Y-m-d', $now) . '.json';
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            return;
        }
        $new = !is_file($file);
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }
            $data = json_decode((string) stream_get_contents($handle), true);
            $data = is_array($data) ? $data : [];
            $hour = gmdate('H', $now);
            $who = $signedIn ? 'signed' : 'anon';
            $data[$hour][$who][$kind] = (int) ($data[$hour][$who][$kind] ?? 0) + 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($data));
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        if ($new) {
            $this->prune($now);
        }
    }

    /**
     * The counts per hour, newest last.
     *
     * @return array<string, array{anon: array<string, int>, signed: array<string, int>}> keyed "Y-m-d H"
     */
    public function hours(int $count, ?int $now = null): array
    {
        $now ??= time();
        $out = [];
        $files = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $t = $now - $i * 3600;
            $day = gmdate('Y-m-d', $t);
            if (!array_key_exists($day, $files)) {
                $data = json_decode((string) @file_get_contents($this->dir . "/$day.json"), true);
                $files[$day] = is_array($data) ? $data : [];
            }
            $row = $files[$day][gmdate('H', $t)] ?? [];
            $entry = [];
            foreach (['anon', 'signed'] as $who) {
                foreach (self::KINDS as $kind) {
                    $entry[$who][$kind] = (int) ($row[$who][$kind] ?? 0);
                }
            }
            $out[$day . ' ' . gmdate('H', $t)] = $entry;
        }
        return $out;
    }

    private function prune(int $now): void
    {
        $limit = gmdate('Y-m-d', $now - self::KEEP_DAYS * 86400);
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            if (basename($file, '.json') < $limit) {
                @unlink($file);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Newsstand\Nntp;

/**
 * A token bucket for new NNTP connections, shared by all PHP processes through a locked file in var/.
 *
 * Why: every web visitor reaches INN from 127.0.0.1, so crawlers and crowds would otherwise decide INN's
 * load. When the budget is empty, pages serve a cached copy or a 503 with Retry-After instead of
 * connecting. Until 2026-12-18 the loopback listener ran from inetd with a spawn-rate limit (50 per 60 s)
 * that closes it for ten minutes, for everyone, when exceeded; it is now a standalone nnrpd without one.
 *
 * In any 60-second window at most  burst + perMinute  connections can start. If the listener has a spawn
 * limit (nntp_spawn_limit), keep that sum well below it.
 *
 * A caller can ask to leave some tokens in the bucket ($keep): anonymous readers only take a token while
 * more than the reserved share is left, so a crowd of them cannot spend what signed-in readers need.
 */
final class ConnectionBudget
{
    public function __construct(
        private readonly string $file,
        private readonly int $perMinute,
        private readonly int $burst,
    ) {
    }

    /** Takes one token if one is available beyond the $keep tokens left for others. Never blocks. */
    public function take(?float $now = null, int $keep = 0): bool
    {
        $keep = $this->keep($keep);
        return $this->withState(function (float $tokens) use ($keep) {
            return $tokens >= 1 + $keep ? [$tokens - 1, true] : [$tokens, false];
        }, $now);
    }

    /** Seconds until take() with the same $keep can succeed (for Retry-After). */
    public function secondsUntilToken(?float $now = null, int $keep = 0): int
    {
        $keep = $this->keep($keep);
        return $this->withState(function (float $tokens) use ($keep) {
            $missing = max(0.0, 1 + $keep - $tokens);
            return [$tokens, (int) ceil($missing * 60 / max(1, $this->perMinute))];
        }, $now);
    }

    /** A reserve can never be the whole bucket: everyone may take the last token of a full one. */
    private function keep(int $keep): int
    {
        return max(0, min($keep, $this->burst - 1));
    }

    /**
     * @template T
     * @param \Closure(float): array{0: float, 1: T} $fn
     * @return T
     */
    private function withState(\Closure $fn, ?float $now): mixed
    {
        $now ??= microtime(true);
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $handle = @fopen($this->file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            // Fail closed: without the shared state we cannot know the rate.
            throw new NntpException('Connection budget unavailable');
        }
        try {
            $raw = stream_get_contents($handle);
            [$tokens, $last] = array_map('floatval', explode(' ', trim((string) $raw)) + [1 => 0]);
            if ($raw === '' || $raw === false) {
                [$tokens, $last] = [(float) $this->burst, $now];
            }
            $elapsed = max(0.0, $now - $last);
            $tokens = min((float) $this->burst, $tokens + $elapsed * $this->perMinute / 60);
            [$tokens, $result] = $fn($tokens);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, sprintf('%.4f %.4f', $tokens, $now));
            fflush($handle);
            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

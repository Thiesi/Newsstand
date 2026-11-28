<?php

declare(strict_types=1);

namespace Newsstand\Auth;

/**
 * One line per login attempt that got past the form checks: time, address as typed, visitor IP,
 * result (ok, failed, throttled). INN and the central check on Mail only see 127.0.0.1, so this file
 * is where a guessing attack on the web form shows up with its real addresses. Tab-separated, UTC,
 * same layout idea as var/log/posts.log. Passwords are never logged.
 */
final class LoginLog
{
    public function __construct(private readonly string $file)
    {
    }

    /** Never throws: a log problem must not block logins. It goes to the error log instead. */
    public function record(string $user, string $ip, string $result, ?int $now = null): void
    {
        $clean = static fn (string $s, int $max): string => mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($s, 'UTF-8')) ?? '', 0, $max);
        $line = implode("\t", [
            gmdate('Y-m-d\TH:i:s\Z', $now ?? time()),
            $clean($user, 254),
            $clean($ip, 64),
            $clean($result, 100),
        ]) . "\n";
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (@file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log("Newsstand: cannot write the login log ($result)");
        }
    }
}

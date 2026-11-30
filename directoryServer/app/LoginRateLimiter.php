<?php
declare(strict_types=1);

namespace OvertePHP;

/** File-locked throttling for password-grant authentication attempts. */
final class LoginRateLimiter
{
    private static function key(string $ip, string $login): string
    {
        return hash('sha256', strtolower(trim($ip)) . "\0" . strtolower(trim($login)));
    }

    private static function withState(string $storagePath, callable $callback): mixed
    {
        $directory = rtrim($storagePath, DIRECTORY_SEPARATOR);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            $empty = [];
            return $callback($empty);
        }
        $lockPath = $directory . DIRECTORY_SEPARATOR . '.login-rate-limit.lock';
        $statePath = $directory . DIRECTORY_SEPARATOR . '.login-rate-limit.json';
        $lock = @fopen($lockPath, 'c');
        if (!$lock) {
            $empty = [];
            return $callback($empty);
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                $empty = [];
                return $callback($empty);
            }
            $raw = is_file($statePath) ? @file_get_contents($statePath) : '';
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            if (!is_array($state)) $state = [];
            $result = $callback($state);
            $json = json_encode($state, JSON_UNESCAPED_SLASHES);
            if (is_string($json)) {
                $temp = $statePath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                if (@file_put_contents($temp, $json, LOCK_EX) !== false) {
                    @chmod($temp, 0600);
                    @rename($temp, $statePath);
                }
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function blockedFor(string $storagePath, string $ip, string $login, array $config): int
    {
        $key = self::key($ip, $login);
        return self::withState($storagePath, static function (array &$state) use ($key): int {
            $entry = $state[$key] ?? [];
            $remaining = max(0, (int)($entry['blocked_until'] ?? 0) - time());
            if ($remaining === 0 && isset($state[$key]['blocked_until'])) {
                unset($state[$key]['blocked_until']);
            }
            return $remaining;
        });
    }

    public static function recordFailure(string $storagePath, string $ip, string $login, array $config): int
    {
        $key = self::key($ip, $login);
        $maximum = max(1, (int)($config['login_rate_limit_attempts'] ?? 8));
        $window = max(60, (int)($config['login_rate_limit_window_seconds'] ?? 900));
        $lockout = max(60, (int)($config['login_rate_limit_lockout_seconds'] ?? 900));
        return self::withState($storagePath, static function (array &$state) use ($key, $maximum, $window, $lockout): int {
            $now = time();
            $entry = is_array($state[$key] ?? null) ? $state[$key] : [];
            $attempts = array_values(array_filter($entry['attempts'] ?? [], static fn($stamp): bool => is_int($stamp) && $stamp > $now - $window));
            $attempts[] = $now;
            $entry['attempts'] = $attempts;
            if (count($attempts) >= $maximum) $entry['blocked_until'] = $now + $lockout;
            $state[$key] = $entry;
            return max(0, (int)($entry['blocked_until'] ?? 0) - $now);
        });
    }

    public static function clear(string $storagePath, string $ip, string $login): void
    {
        $key = self::key($ip, $login);
        self::withState($storagePath, static function (array &$state) use ($key): void {
            unset($state[$key]);
        });
    }
}

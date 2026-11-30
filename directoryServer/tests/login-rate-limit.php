<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\LoginRateLimiter;

$dir = sys_get_temp_dir() . '/overte-login-rate-limit-' . bin2hex(random_bytes(4));
$config = [
    'login_rate_limit_attempts' => 3,
    'login_rate_limit_window_seconds' => 60,
    'login_rate_limit_lockout_seconds' => 60,
];
$ip = '192.0.2.10';
$login = 'TestUser';

assert(LoginRateLimiter::blockedFor($dir, $ip, $login, $config) === 0);
assert(LoginRateLimiter::recordFailure($dir, $ip, $login, $config) === 0);
assert(LoginRateLimiter::recordFailure($dir, $ip, $login, $config) === 0);
$retryAfter = LoginRateLimiter::recordFailure($dir, $ip, $login, $config);
assert($retryAfter > 0);
assert(LoginRateLimiter::blockedFor($dir, $ip, $login, $config) > 0);
assert(LoginRateLimiter::blockedFor($dir, '192.0.2.11', $login, $config) === 0);
assert(LoginRateLimiter::blockedFor($dir, $ip, 'another-user', $config) === 0);

LoginRateLimiter::clear($dir, $ip, $login);
assert(LoginRateLimiter::blockedFor($dir, $ip, $login, $config) === 0);
assert(LoginRateLimiter::recordFailure($dir, $ip, $login, $config) === 0);

foreach (glob($dir . '/.*') ?: [] as $path) if (is_file($path)) @unlink($path);
foreach (glob($dir . '/*') ?: [] as $path) if (is_file($path)) @unlink($path);
@rmdir($dir);
echo "Login rate-limit tests passed.\n";

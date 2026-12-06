<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\FederationNotificationService;
use OvertePHP\JsonStore;

$path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-notify-' . bin2hex(random_bytes(5));
$store = new JsonStore($path);
$config = [
    'metaverse_server_url' => 'https://receiver.example.org',
    'metaverse_name' => 'Receiver',
    'email_enabled' => true,
    'email_from' => 'noreply@example.org',
];

try {
    FederationNotificationService::receive($store, $config, [
        'node' => 'https://receiver.example.org',
    ], '192.0.2.10');
    throw new RuntimeException('A server was allowed to send a referral request to itself.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'itself')) {
        throw $error;
    }
}

try {
    FederationNotificationService::receive($store, [
        'metaverse_server_url' => 'https://receiver.example.org',
        'email_enabled' => false,
    ], [
        'node' => 'https://sender.example.org',
    ], '192.0.2.10');
    throw new RuntimeException('A referral notification was accepted while email notifications were disabled.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'not enabled')) {
        throw $error;
    }
}

$reflection = new ReflectionClass($store);
$property = $reflection->getProperty('directory');
$property->setAccessible(true);
foreach (glob($path . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
@rmdir($path);

echo "Federation notification tests passed.\n";

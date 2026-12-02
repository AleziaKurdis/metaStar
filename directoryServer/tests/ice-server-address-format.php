<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\DomainService;

$address = DomainService::effectiveIceServerAddress([
    'default_ice_server_url' => 'https://ice.example.org:443',
    'default_ice_server_port' => 7337,
    'metaverse_server_url' => 'https://directory.example.org',
]);
if ($address !== 'ice.example.org:7337') {
    throw new RuntimeException('ICE address must omit the URL scheme and use the configured UDP port.');
}

$ipv6Address = DomainService::effectiveIceServerAddress([
    'default_ice_server_url' => 'https://[2001:db8::1]:443',
    'default_ice_server_port' => 7337,
]);
if ($ipv6Address !== '[2001:db8::1]:7337') {
    throw new RuntimeException('IPv6 ICE addresses must retain brackets.');
}

echo "Iamus-compatible ICE address tests passed.\n";

<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\FederationService;

$valid = FederationService::normalizeReferralUrl(' https://directory.example.org/server/ ');
if ($valid !== 'https://directory.example.org/server') {
    throw new RuntimeException('Referral URL normalization failed.');
}

$invalidUrls = [
    'http://directory.example.org',
    'https://127.0.0.1',
    'https://user:password@directory.example.org',
    'https://directory.example.org/?token=secret',
    'https://directory.example.org/#fragment',
    'https://directory.example.org:8443',
];
foreach ($invalidUrls as $url) {
    try {
        FederationService::normalizeReferralUrl($url);
    } catch (RuntimeException $error) {
        continue;
    }
    throw new RuntimeException('An unsafe referral URL was accepted: ' . $url);
}

$publicUrls = FederationService::publicReferralUrls([
    ['id' => 'one', 'url' => 'https://one.example.org', 'whenCreated' => '2026-01-01T00:00:00Z'],
    ['id' => 'two', 'url' => 'https://two.example.org'],
    ['id' => 'duplicate', 'url' => 'https://one.example.org'],
    ['id' => 'empty', 'url' => ''],
    ['id' => 'missing'],
    'invalid-record',
]);
if ($publicUrls !== ['https://one.example.org', 'https://two.example.org']) {
    throw new RuntimeException('Public referral URL extraction exposed invalid data or local metadata.');
}

$selfUrl = 'https://galaxy.example.org';
$selfConfig = ['metaverse_server_url' => $selfUrl];
$selfReferralVariants = [
    'https://galaxy.example.org',
    'https://GALAXY.example.org/',
    'https://galaxy.example.org:443/',
];
foreach ($selfReferralVariants as $url) {
    if (!FederationService::isCurrentDirectoryServer($url, $selfConfig)) {
        throw new RuntimeException('The current Directory Server was not recognized as a self-referral: ' . $url);
    }
}
if (FederationService::isCurrentDirectoryServer('https://other.example.org', $selfConfig)) {
    throw new RuntimeException('A different Directory Server was incorrectly identified as self.');
}
if (FederationService::isCurrentDirectoryServer('https://galaxy.example.org/other', $selfConfig)) {
    throw new RuntimeException('A different deployment path was incorrectly identified as self.');
}

echo "Federation referral validation tests passed.\n";

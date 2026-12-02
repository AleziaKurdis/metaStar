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

echo "Federation referral validation tests passed.\n";

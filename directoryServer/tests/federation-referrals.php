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

// Exercise local Federation List maintenance using an isolated JSON store.
$storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-' . bin2hex(random_bytes(5));
$store = new \OvertePHP\JsonStore($storage);
$config = [
    'metaverse_server_url' => 'https://local.example.org/server',
    'metaverse_name' => 'Local Galaxy',
    'metaverse_description' => 'Initial description',
    'default_place' => 'Welcome',
];
$expectedSequence = array_sum(array_map('ord', str_split($config['metaverse_server_url'])));
if (FederationService::sequenceForNode($config['metaverse_server_url']) !== $expectedSequence) {
    throw new RuntimeException('The URL sequence calculation is incorrect.');
}
$added = FederationService::propagationProcess($store, $config, 1700000000);
if (($added['action'] ?? '') !== 'added' ||
    ($added['entry']['whenModified'] ?? '') !== gmdate('c', 1700000000) ||
    ($added['entry']['sequence'] ?? null) !== $expectedSequence) {
    throw new RuntimeException('The current Directory Server was not added with its expected timestamp and sequence.');
}
$unchanged = FederationService::propagationProcess($store, $config, 1700000100);
if (($unchanged['action'] ?? '') !== 'unchanged' ||
    ($unchanged['entry']['whenModified'] ?? '') !== gmdate('c', 1700000000) ||
    ($unchanged['entry']['sequence'] ?? null) !== $expectedSequence) {
    throw new RuntimeException('An unchanged Directory Server entry had its timestamp refreshed.');
}
$config['metaverse_description'] = 'Updated description';
$updated = FederationService::propagationProcess($store, $config, 1700000200);
if (($updated['action'] ?? '') !== 'updated' ||
    ($updated['entry']['description'] ?? '') !== 'Updated description' ||
    ($updated['entry']['whenModified'] ?? '') !== gmdate('c', 1700000200)) {
    throw new RuntimeException('Changed Directory Server data was not updated with a new timestamp.');
}

// Backfill a pre-sequence record without changing its metadata timestamp.
$legacy = new \OvertePHP\JsonStore($storage . '-legacy');
$legacy->insert('federation', [
    'id' => 'legacy-entry',
    'node' => $config['metaverse_server_url'],
    'name' => $config['metaverse_name'],
    'description' => $config['metaverse_description'],
    'default_place' => $config['default_place'],
    'whenModified' => gmdate('c', 1699999000),
]);
$legacyResult = FederationService::manageCurrentDirectory($legacy, $config, 1700000300);
if (($legacyResult['action'] ?? '') !== 'unchanged' ||
    ($legacyResult['entry']['sequence'] ?? null) !== $expectedSequence ||
    ($legacyResult['entry']['whenModified'] ?? '') !== gmdate('c', 1699999000)) {
    throw new RuntimeException('A legacy Federation entry was not backfilled without refreshing its metadata timestamp.');
}
foreach (glob($storage . '-legacy' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($storage . '-legacy');

// Verify sequence ordering, circular windows, radius defaults, and public-field filtering.
$windowEntries = [
    ['node' => 'https://node-c.example.org', 'sequence' => 30, 'name' => 'C'],
    ['node' => 'https://node-a.example.org', 'sequence' => 10, 'name' => 'A'],
    ['node' => 'https://node-e.example.org', 'sequence' => 50, 'name' => 'E'],
    ['node' => 'https://node-b.example.org', 'sequence' => 20, 'name' => 'B'],
    ['node' => 'https://node-d.example.org', 'sequence' => 40, 'name' => 'D'],
];
$orderedWindow = FederationService::publicFederationList($windowEntries, 'https://node-a.example.org', 1);
if (array_column($orderedWindow, 'name') !== ['E', 'A', 'B']) {
    throw new RuntimeException('The radius-one federation window was not sorted and wrapped circularly.');
}
$fullWindow = FederationService::publicFederationList($windowEntries, 'https://node-a.example.org', 10);
if (array_column($fullWindow, 'name') !== ['A', 'B', 'C', 'D', 'E']) {
    throw new RuntimeException('A radius larger than the list did not return the complete sorted list.');
}
$defaultWindow = FederationService::publicFederationList($windowEntries, 'https://node-a.example.org');
if (array_column($defaultWindow, 'name') !== ['A', 'B', 'C', 'D', 'E']) {
    throw new RuntimeException('The default radius did not return the complete small federation list.');
}
$tiedSequenceEntries = [
    ['node' => 'https://z.example.org', 'sequence' => 100, 'name' => 'Z'],
    ['node' => 'https://a.example.org', 'sequence' => 100, 'name' => 'A'],
];
$tiedSequenceWindow = FederationService::publicFederationList($tiedSequenceEntries, 'https://a.example.org', 1);
if (array_column($tiedSequenceWindow, 'name') !== ['A', 'Z']) {
    throw new RuntimeException('Federation entries with equal sequences were not ordered by URL.');
}
$zeroRadius = FederationService::publicFederationList($windowEntries, 'https://node-a.example.org', 0);
if (array_column($zeroRadius, 'name') !== ['A']) {
    throw new RuntimeException('A zero radius did not return only the current Directory Server.');
}
$missingCurrent = FederationService::publicFederationList($windowEntries, 'https://missing.example.org', 1);
if (count($missingCurrent) !== 5) {
    throw new RuntimeException('A missing current Directory Server did not safely return the full list.');
}

$publicList = FederationService::publicFederationList($store->all('federation'), 'https://local.example.org/server');
if (count($publicList) !== 1 || array_keys($publicList[0]) !== ['node', 'name', 'description', 'default_place'] ||
    $publicList[0]['node'] !== 'https://local.example.org/server') {
    throw new RuntimeException('The public Federation List did not expose the expected fields.');
}
foreach (glob($storage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($storage);

echo "Federation current-directory maintenance tests passed.\n";


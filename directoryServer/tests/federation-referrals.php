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

// Propagation requests are trusted only when their normalized node URL is
// already present in the local Federation List or configured Referrals.
$trustStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-trust-' . bin2hex(random_bytes(5));
$trustStore = new \OvertePHP\JsonStore($trustStorage);
$trustStore->insert('federation', [
    'id' => 'known-peer',
    'node' => 'https://peer.example.org/server',
    'name' => 'Known Peer',
    'description' => 'Known through federation',
    'default_place' => 'Arrival',
    'whenModified' => '2026-01-02T03:04:05+00:00',
    'lastProcessedTime' => 123456789,
]);
$trustStore->insert('federation_referrals', [
    'id' => 'known-referral',
    'url' => 'https://referral.example.org/directory',
]);
if (!FederationService::isTrustedPropagationNode($trustStore, 'https://PEER.example.org:443/server/')) {
    throw new RuntimeException('A known Federation List node was not trusted after URL normalization.');
}
if (!FederationService::isTrustedPropagationNode($trustStore, 'https://referral.example.org/directory/')) {
    throw new RuntimeException('A configured referral was not trusted after URL normalization.');
}
if (FederationService::isTrustedPropagationNode($trustStore, 'https://unknown.example.org')) {
    throw new RuntimeException('An unknown propagation node was trusted.');
}
if (FederationService::isTrustedPropagationNode($trustStore, 'http://peer.example.org/server')) {
    throw new RuntimeException('An invalid propagation URL was trusted.');
}
$propagationList = FederationService::propagationFederationList($trustStore->all('federation'));
if (count($propagationList) !== 1 ||
    array_keys($propagationList[0]) !== ['node', 'name', 'description', 'default_place', 'whenModified'] ||
    ($propagationList[0]['whenModified'] ?? '') !== '2026-01-02T03:04:05+00:00' ||
    array_key_exists('lastProcessedTime', $propagationList[0]) ||
    array_key_exists('id', $propagationList[0])) {
    throw new RuntimeException('The propagation Federation List exposed incorrect fields or local metadata.');
}
foreach (glob($trustStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($trustStorage);

// Exercise local Federation List maintenance using an isolated JSON store.
$storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-' . bin2hex(random_bytes(5));
$store = new \OvertePHP\JsonStore($storage);
$config = [
    'metaverse_server_url' => 'https://local.example.org/server',
    'metaverse_name' => 'Local Galaxy',
    'metaverse_description' => 'Initial description',
    'default_place' => 'Welcome',
];
$added = FederationService::propagationProcess($store, $config, 1700000000);
if (($added['action'] ?? '') !== 'added' || ($added['entry']['whenModified'] ?? '') !== gmdate('c', 1700000000)) {
    throw new RuntimeException('The current Directory Server was not added with the expected timestamp.');
}
$unchanged = FederationService::propagationProcess($store, $config, 1700000100);
if (($unchanged['action'] ?? '') !== 'unchanged' || ($unchanged['entry']['whenModified'] ?? '') !== gmdate('c', 1700000000)) {
    throw new RuntimeException('An unchanged Directory Server entry had its timestamp refreshed.');
}
$config['metaverse_description'] = 'Updated description';
$updated = FederationService::propagationProcess($store, $config, 1700000200);
if (($updated['action'] ?? '') !== 'updated' ||
    ($updated['entry']['description'] ?? '') !== 'Updated description' ||
    ($updated['entry']['whenModified'] ?? '') !== gmdate('c', 1700000200)) {
    throw new RuntimeException('Changed Directory Server data was not updated with a new timestamp.');
}
$publicList = FederationService::publicFederationList($store->all('federation'));
if (count($publicList) !== 1 || array_keys($publicList[0]) !== ['node', 'name', 'description', 'default_place'] ||
    $publicList[0]['node'] !== 'https://local.example.org/server') {
    throw new RuntimeException('The public Federation List did not expose the expected fields.');
}
// Exercise the timed peer and referral propagation with a deterministic transport.
$syncStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-sync-' . bin2hex(random_bytes(5));
$syncStore = new \OvertePHP\JsonStore($syncStorage);
$syncNow = 1800000000;
$syncStore->insert('federation', [
    'id' => 'local',
    'node' => 'https://local.example.org/server',
    'name' => 'Local',
    'description' => '',
    'default_place' => '',
    'whenModified' => gmdate('c', $syncNow - 1000),
]);
$syncStore->insert('federation', [
    'id' => 'peer',
    'node' => 'https://peer.example.org',
    'name' => 'Peer',
    'description' => '',
    'default_place' => '',
    'whenModified' => gmdate('c', $syncNow - 1000),
    'lastProcessedTime' => 0,
]);
$syncStore->insert('federation', [
    'id' => 'existing',
    'node' => 'https://existing.example.org',
    'name' => 'Old name',
    'description' => '',
    'default_place' => '',
    'whenModified' => gmdate('c', $syncNow - 2000),
    'lastProcessedTime' => 77,
]);
$syncStore->insert('federation_referrals', [
    'id' => 'referral',
    'url' => 'https://referral.example.org',
]);
$syncStore->insert('federation', [
    'id' => 'stale',
    'node' => 'https://stale.example.org',
    'name' => 'Stale',
    'description' => '',
    'default_place' => '',
    'whenModified' => gmdate('c', $syncNow - 2000),
]);
$syncStore->insert('federation', [
    'id' => 'remote-referral-kept',
    'node' => 'https://remote-kept.example.org',
    'name' => 'Remote referral',
    'description' => '',
    'default_place' => '',
    'whenModified' => gmdate('c', $syncNow - 2000),
]);

$incoming = [
    [
        'node' => 'https://peer.example.org',
        'name' => 'Peer',
        'description' => '',
        'default_place' => '',
        'whenModified' => gmdate('c', $syncNow - 1000),
    ],
    [
        'node' => 'https://existing.example.org',
        'name' => 'New name',
        'description' => 'Updated remotely',
        'default_place' => 'Main',
        'whenModified' => gmdate('c', $syncNow - 500),
    ],
    [
        'node' => 'https://new.example.org',
        'name' => 'New Directory',
        'description' => 'Discovered through federation',
        'default_place' => 'Arrival',
        'whenModified' => gmdate('c', $syncNow - 300),
    ],
];
$transportCalls = [];
$fakeTransport = static function (string $url, string $node) use (&$transportCalls, $incoming): array {
    $transportCalls[] = [$url, $node];
    if ($url === 'https://referral.example.org') {
        // Older servers used "distrust" for an authorization rejection.
        return ['status' => 'distrust'];
    }
    return ['status' => 'success', 'data' => ['federation' => $incoming]];
};
$syncConfig = [
    'metaverse_server_url' => 'https://local.example.org/server',
    'debug' => ['enabled' => true],
    'federation_propagation_interval_seconds' => 10,
    'federation_peer_interval_seconds' => 20,
];
$fakeReferralTransport = static fn(string $url): array => [
    'status' => 'success',
    'data' => ['referrals' => ['https://local.example.org/server', 'https://remote-kept.example.org']],
];
$syncResult = FederationService::TimerLoopPropagation(
    $syncStore,
    $syncConfig,
    $syncNow,
    $fakeTransport,
    $fakeReferralTransport
);
if (($syncResult['federation_peer'] ?? '') !== 'processed' || ($syncResult['referrals'] ?? '') !== 'processed' ||
    count($transportCalls) !== 2) {
    throw new RuntimeException('Timed federation propagation did not process one peer and all referrals.');
}
$peer = $syncStore->first('federation', static fn(array $entry): bool => ($entry['id'] ?? '') === 'peer');
$existing = $syncStore->first('federation', static fn(array $entry): bool => ($entry['id'] ?? '') === 'existing');
$newEntry = $syncStore->first('federation', static fn(array $entry): bool => ($entry['node'] ?? '') === 'https://new.example.org');
$referralNode = $syncStore->first('federation', static fn(array $entry): bool => ($entry['node'] ?? '') === 'https://referral.example.org');
$timerState = $syncStore->first('federation_state', static fn(array $entry): bool => ($entry['id'] ?? '') === 'timers');
$staleNode = $syncStore->first('federation', static fn(array $entry): bool => ($entry['id'] ?? '') === 'stale');
$remoteKeptNode = $syncStore->first('federation', static fn(array $entry): bool => ($entry['id'] ?? '') === 'remote-referral-kept');
if (($peer['lastProcessedTime'] ?? 0) !== $syncNow ||
    ($existing['name'] ?? '') !== 'New name' || ($existing['lastProcessedTime'] ?? 0) !== 77 ||
    ($newEntry['lastProcessedTime'] ?? 0) !== $syncNow || $referralNode !== null ||
    $staleNode !== null || $remoteKeptNode === null ||
    ($timerState['processingTime'] ?? 0) !== $syncNow ||
    ($timerState['referralCheckLastProcessingTime'] ?? 0) !== $syncNow) {
    throw new RuntimeException('Federation merge or timer persistence failed.');
}

// Reciprocity transitions use the existing public Referral API. A successful
// response without our URL marks the referral non-reciprocal and removes its
// local Federation List entry; a later reciprocal response restores trust.
$reciprocityStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-reciprocity-' . bin2hex(random_bytes(5));
$reciprocityStore = new \OvertePHP\JsonStore($reciprocityStorage);
$reciprocityStore->insert('federation', [
    'id' => 'reciprocal-peer',
    'node' => 'https://peer.example.org',
    'name' => 'Peer',
    'description' => '',
    'default_place' => '',
    'whenModified' => gmdate('c', 1700000000),
]);
$reciprocityStore->insert('federation_referrals', [
    'id' => 'reciprocal-referral',
    'url' => 'https://peer.example.org',
    'trustStatus' => 'trusted',
]);
$reciprocityConfig = [
    'metaverse_server_url' => 'https://local.example.org/server',
    'debug' => ['enabled' => true],
    'federation_propagation_interval_seconds' => 1,
    'federation_peer_interval_seconds' => 1,
];
$nonReciprocalResult = FederationService::TimerLoopPropagation(
    $reciprocityStore,
    $reciprocityConfig,
    1900000000,
    static fn(): array => ['status' => 'success', 'data' => ['federation' => []]],
    static fn(): array => ['status' => 'success', 'data' => ['referrals' => []]]
);
$nonReciprocal = $reciprocityStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'reciprocal-referral');
if (($nonReciprocal['trustStatus'] ?? '') !== 'non-reciprocal' ||
    $reciprocityStore->first('federation', static fn(array $item): bool => ($item['id'] ?? '') === 'reciprocal-peer') !== null ||
    FederationService::publicReferralUrls($reciprocityStore->all('federation_referrals')) !== ['https://peer.example.org']) {
    throw new RuntimeException('A non-reciprocal referral was not blocked locally or remained undiscoverable for reciprocity recovery.');
}
$restoredResult = FederationService::TimerLoopPropagation(
    $reciprocityStore,
    $reciprocityConfig,
    1900000002,
    static fn(): array => ['status' => 'success', 'data' => ['federation' => []]],
    static fn(): array => ['status' => 'success', 'data' => ['referrals' => ['https://local.example.org/server']]]
);
$restored = $reciprocityStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'reciprocal-referral');
if (($restored['trustStatus'] ?? '') !== 'trusted' ||
    FederationService::publicReferralUrls($reciprocityStore->all('federation_referrals')) !== ['https://peer.example.org']) {
    throw new RuntimeException('A referral was not restored after reciprocity was established.');
}
foreach (glob($reciprocityStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($reciprocityStorage);

// Adding a referral performs an immediate reciprocity check using the
// existing public Referral API response shape.
$immediateStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-federation-immediate-' . bin2hex(random_bytes(5));
$immediateStore = new \OvertePHP\JsonStore($immediateStorage);
$immediateStore->insert('federation_referrals', [
    'id' => 'immediate-referral',
    'url' => 'https://immediate-peer.example.org',
    'trustStatus' => 'trusted',
]);
$immediateStore->insert('federation', [
    'id' => 'immediate-peer',
    'node' => 'https://immediate-peer.example.org',
    'name' => 'Immediate Peer',
]);
$notReciprocal = FederationService::verifyReferralReciprocity(
    $immediateStore,
    'https://immediate-peer.example.org',
    'https://local.example.org/server',
    2000000000,
    static fn(): array => ['status' => 'success', 'data' => ['referrals' => []]]
);
$immediateReferral = $immediateStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'immediate-referral');
if ($notReciprocal || ($immediateReferral['trustStatus'] ?? '') !== 'non-reciprocal' ||
    $immediateStore->first('federation', static fn(array $item): bool => ($item['id'] ?? '') === 'immediate-peer') !== null) {
    throw new RuntimeException('The immediate referral check did not mark a one-way referral non-reciprocal.');
}
$reciprocal = FederationService::verifyReferralReciprocity(
    $immediateStore,
    'https://immediate-peer.example.org',
    'https://local.example.org/server',
    2000000001,
    static fn(): array => ['status' => 'success', 'data' => ['referrals' => ['https://LOCAL.example.org/server/']]]
);
$immediateReferral = $immediateStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'immediate-referral');
if (!$reciprocal || ($immediateReferral['trustStatus'] ?? '') !== 'trusted') {
    throw new RuntimeException('The immediate referral check did not recognize a reciprocal referral.');
}
foreach (glob($immediateStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($immediateStorage);

// Test-only overrides must not affect production when debug mode is disabled.
$productionConfig = [
    'metaverse_server_url' => 'https://local.example.org/server',
    'federation_propagation_interval_seconds' => 10,
    'federation_peer_interval_seconds' => 20,
];
$waiting = FederationService::TimerLoopPropagation(
    $syncStore,
    $productionConfig,
    $syncNow + 10,
    static function (): array {
        throw new RuntimeException('Production unexpectedly honored test-only timer overrides.');
    }
);
if (($waiting['timer'] ?? '') !== 'waiting') {
    throw new RuntimeException('Production timer intervals were changed by test-only overrides.');
}

// In debug mode, the short global interval is honored, while the longer
// peer/referral interval still prevents those phases from running too early.
$notYetDue = FederationService::TimerLoopPropagation(
    $syncStore,
    $syncConfig,
    $syncNow + 11,
    static function (): array {
        throw new RuntimeException('A peer or referral was checked before its test interval elapsed.');
    }
);
if (($notYetDue['timer'] ?? '') !== 'processed' ||
    ($notYetDue['federation_peer'] ?? '') !== 'none' ||
    ($notYetDue['referrals'] ?? '') !== 'waiting') {
    throw new RuntimeException('The debug-only peer/referral interval was not enforced.');
}

$dueAgain = FederationService::TimerLoopPropagation(
    $syncStore,
    $syncConfig,
    $syncNow + 22,
    $fakeTransport,
    $fakeReferralTransport
);
if (($dueAgain['federation_peer'] ?? '') !== 'processed' ||
    ($dueAgain['referrals'] ?? '') !== 'processed') {
    throw new RuntimeException('Peer and referral propagation did not resume after the debug interval.');
}
foreach (glob($syncStorage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($syncStorage);

foreach (glob($storage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($storage);

echo "Federation current-directory maintenance tests passed.\n";


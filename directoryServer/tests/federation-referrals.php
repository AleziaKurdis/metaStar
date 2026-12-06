<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\FederationService;
use OvertePHP\JsonStore;

function federationTestStore(string $label): JsonStore
{
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metastar-' . $label . '-' . bin2hex(random_bytes(5));
    return new JsonStore($path);
}

function federationCleanup(JsonStore $store): void
{
    $reflection = new ReflectionClass($store);
    $property = $reflection->getProperty('directory');
    $property->setAccessible(true);
    $path = $property->getValue($store);
    foreach (glob($path . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
    @rmdir($path);
}

function runGraph(
    JsonStore $store,
    int $now,
    array $links,
    array $localLinks,
    int $expiration = 2592000
): array {
    foreach ($store->all('federation_referrals') as $referral) {
        $store->delete('federation_referrals', (string)$referral['id']);
    }
    foreach ($localLinks as $i => $url) {
        $store->insert('federation_referrals', [
            'id' => 'local-' . $i,
            'url' => $url,
            'trustStatus' => 'trusted',
        ]);
    }
    $config = [
        'metaverse_server_url' => 'https://a.example.org',
        'debug' => ['enabled' => true],
        'federation_propagation_interval_seconds' => 1,
        'federation_peer_interval_seconds' => 1,
        'federation_link_expiration_seconds' => $expiration,
    ];
    $referralTransport = static function (string $url) use (&$links): array {
        if (!array_key_exists($url, $links) || $links[$url] === false) {
            throw new RuntimeException('Simulated unreachable Directory Server.');
        }
        return ['status' => 'success', 'data' => ['referrals' => $links[$url]]];
    };
    $transport = static fn(string $url, string $node): array => [
        'status' => 'success',
        'data' => ['federation' => []],
    ];
    FederationService::TimerLoopPropagation($store, $config, $now, $transport, $referralTransport);
    $nodes = [];
    foreach ($store->all('federation') as $entry) $nodes[] = $entry['node'];
    sort($nodes);
    return $nodes;
}

$self = 'https://a.example.org';
$b = 'https://b.example.org';
$c = 'https://c.example.org';
$d = 'https://d.example.org';
$e = 'https://e.example.org';
$now = 2000000000;

$store = federationTestStore('federation-graph');
$store->insert('federation', ['id' => 'self', 'node' => $self, 'name' => 'A']);
$store->insert('federation', ['id' => 'old-b', 'node' => $b, 'name' => 'B']);
$store->insert('federation', ['id' => 'old-c', 'node' => $c, 'name' => 'C']);
$store->insert('federation', ['id' => 'old-d', 'node' => $d, 'name' => 'D']);
$links = [
    $b => [$self, $c, $d],
    $c => [$b],
    $d => [$self, $b],
];
$nodes = runGraph($store, $now, $links, [$b, $d]);
if ($nodes !== [$self, $b, $c, $d]) {
    throw new RuntimeException('The graph did not include the connected reciprocal federation component.');
}

// B removes its link to D, but A-D remains reciprocal: D must stay reachable.
$links[$b] = [$self, $c];
$nodes = runGraph($store, $now + 2, $links, [$b, $d]);
if ($nodes !== [$self, $b, $c, $d]) {
    throw new RuntimeException('Removing one edge incorrectly expelled a node that remained reachable by another path.');
}

// A also removes A-D. D is now disconnected and must disappear, despite stale cached/incoming membership.
$nodes = runGraph($store, $now + 4, $links, [$b]);
if ($nodes !== [$self, $b, $c]) {
    throw new RuntimeException('A disconnected node was retained by stale federation membership.');
}

// A one-way referral is not enough to establish membership.
$links[$e] = [];
$nodes = runGraph($store, $now + 6, $links, [$b, $e]);
if (in_array($e, $nodes, true)) {
    throw new RuntimeException('A one-way referral incorrectly created a federation link.');
}

// A transient outage preserves a previously verified reciprocal link.
$links[$b] = false;
$nodes = runGraph($store, $now + 8, $links, [$b], 5);
if (!in_array($b, $nodes, true)) {
    throw new RuntimeException('A transient outage prematurely removed a cached reciprocal link.');
}

// Once the configured grace period expires, cached links are inactive.
$nodes = runGraph($store, $now + 14, $links, [$b], 5);
if (in_array($b, $nodes, true)) {
    throw new RuntimeException('An expired unreachable referral remained connected.');
}

// A later successful response can restore the edge, but only if it is reciprocal.
$links[$b] = [$self];
$nodes = runGraph($store, $now + 16, $links, [$b], 5);
if (!in_array($b, $nodes, true)) {
    throw new RuntimeException('A returning server with a reciprocal link did not rejoin the graph.');
}

// The admin-visible trust status follows the latest successful remote
// Referral API snapshot: reciprocal -> non-reciprocal -> reciprocal.
$statusStore = federationTestStore('federation-trust-status');
$statusStore->insert('federation_referrals', [
    'id' => 'status-b',
    'url' => $b,
    'trustStatus' => 'non-reciprocal',
]);
$statusLinks = [$b => [$self]];
$statusConfig = [
    'metaverse_server_url' => $self,
    'debug' => ['enabled' => true],
    'federation_propagation_interval_seconds' => 1,
    'federation_peer_interval_seconds' => 1,
];
$statusReferralTransport = static function (string $url) use (&$statusLinks): array {
    if (!array_key_exists($url, $statusLinks)) {
        throw new RuntimeException('Unexpected referral URL in trust-status test.');
    }
    return ['status' => 'success', 'data' => ['referrals' => $statusLinks[$url]]];
};
$statusPropagationTransport = static fn(string $url, string $node): array => [
    'status' => 'success',
    'data' => ['federation' => []],
];
$statusNow = $now + 100;
FederationService::TimerLoopPropagation(
    $statusStore,
    $statusConfig,
    $statusNow,
    $statusPropagationTransport,
    $statusReferralTransport
);
$statusReferral = $statusStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'status-b');
if (($statusReferral['trustStatus'] ?? '') !== 'trusted') {
    throw new RuntimeException('A confirmed reciprocal referral was not marked trusted.');
}

// The remote server removes this server from its published referrals.
$statusLinks[$b] = [];
FederationService::TimerLoopPropagation(
    $statusStore,
    $statusConfig,
    $statusNow + 2,
    $statusPropagationTransport,
    $statusReferralTransport
);
$statusReferral = $statusStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'status-b');
if (($statusReferral['trustStatus'] ?? '') !== 'non-reciprocal') {
    throw new RuntimeException('A successfully observed broken reciprocal link retained a trusted status.');
}

// The remote server adds this server again; the next successful refresh restores trust.
$statusLinks[$b] = [$self];
FederationService::TimerLoopPropagation(
    $statusStore,
    $statusConfig,
    $statusNow + 4,
    $statusPropagationTransport,
    $statusReferralTransport
);
$statusReferral = $statusStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'status-b');
if (($statusReferral['trustStatus'] ?? '') !== 'trusted') {
    throw new RuntimeException('A restored reciprocal referral did not return to trusted status.');
}

// An unavailable check is inconclusive and must not overwrite the last known status.
try {
    FederationService::verifyReferralReciprocity(
        $statusStore,
        $b,
        $self,
        $statusNow + 6,
        static function (string $url): array {
            throw new RuntimeException('Simulated remote outage.');
        }
    );
    throw new RuntimeException('An unavailable reciprocity check did not throw.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Simulated remote outage.') {
        throw $error;
    }
}
$statusReferral = $statusStore->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === 'status-b');
if (($statusReferral['trustStatus'] ?? '') !== 'trusted') {
    throw new RuntimeException('An unavailable reciprocity check changed the last known trust status.');
}

federationCleanup($statusStore);
federationCleanup($store);
echo "Federation reciprocal graph and trust-status tests passed.\\n";

<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\Auth;
use OvertePHP\JsonStore;
use OvertePHP\PlaceKeyVault;

$dir = sys_get_temp_dir() . '/overte-token-hash-test-' . bin2hex(random_bytes(4));
$store = new JsonStore($dir);
$account = $store->insert('accounts', ['username' => 'token-hash-test']);
$config = [
    'owner_token_expire_hours' => 168,
    'domain_token_expire_hours' => 8760,
    'place_api_key_encryption_key' => bin2hex(random_bytes(32))
];
$auth = new Auth($store, $config);

$issued = $auth->createToken($account, ['owner']);
$records = $store->all('tokens');
assert(count($records) === 1);
$stored = $records[0];

// The raw credentials are returned to the issuer, but never persisted.
assert(isset($issued['token'], $issued['refreshToken']));
assert(!array_key_exists('token', $stored));
assert(!array_key_exists('refreshToken', $stored));
assert(hash_equals(hash('sha256', $issued['token']), $stored['tokenHash']));
assert(hash_equals(hash('sha256', $issued['refreshToken']), $stored['refreshTokenHash']));

// Both credential types authenticate against their stored hashes.
assert(($auth->accountForBearer($issued['token'])['id'] ?? null) === $account['id']);
assert(($auth->tokenForRefresh($issued['refreshToken'])['id'] ?? null) === $stored['id']);

// Place API keys remain retrievable for the existing Place API contract.
$placeIssued = $auth->createToken($account, ['place'], -1);
$placeStored = $store->first('tokens', static fn(array $record): bool => ($record['id'] ?? '') === $placeIssued['id']);
assert($placeStored !== null);
assert(!array_key_exists('token', $placeStored) || $placeStored['token'] === null);
assert(!empty($placeStored['tokenEncrypted']));
assert(hash_equals(hash('sha256', $placeIssued['token']), $placeStored['tokenHash']));
assert(PlaceKeyVault::decrypt($placeStored['tokenEncrypted'], $config) === $placeIssued['token']);
assert(!array_key_exists('refreshToken', $placeStored));
assert(hash_equals(hash('sha256', $placeIssued['refreshToken']), $placeStored['refreshTokenHash']));

// Tokens issued before this change remain valid during the transition.
$legacyAccess = 'legacy-access-token';
$legacyRefresh = 'legacy-refresh-token';
$legacy = $store->insert('tokens', [
    'id' => JsonStore::uuid(),
    'token' => $legacyAccess,
    'refreshToken' => $legacyRefresh,
    'accountId' => $account['id'],
    'scope' => ['owner'],
    'whenCreated' => gmdate('c'),
    'expirationTime' => gmdate('c', time() + 3600),
]);
assert(($auth->accountForBearer($legacyAccess)['id'] ?? null) === $account['id']);
assert(($auth->tokenForRefresh($legacyRefresh)['id'] ?? null) === $legacy['id']);

foreach (glob($dir . '/*') ?: [] as $path) @unlink($path);
@rmdir($dir);
echo "Token hashing tests passed.\\n";

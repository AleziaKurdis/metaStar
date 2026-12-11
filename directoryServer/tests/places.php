<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\Auth;
use OvertePHP\DomainService;
use OvertePHP\JsonStore;
use OvertePHP\PlaceService;
use OvertePHP\Maintenance;

$dir = sys_get_temp_dir() . '/overte-place-test-' . bin2hex(random_bytes(4));
$store = new JsonStore($dir);
$account = ['id' => JsonStore::uuid(), 'username' => 'place-owner', 'roles' => ['user']];
$domain = DomainService::create($account, ['label' => 'PlaceTest'], '127.0.0.1');
$domain['numUsers'] = 7;
$domain['timeOfLastHeartbeat'] = gmdate('c');
$store->insert('domains', $domain);
$config = ['domain_token_expire_hours' => 8760, 'owner_token_expire_hours' => 168,
    'place_api_key_encryption_key' => bin2hex(random_bytes(32))];
$GLOBALS['overte_php_config'] = $config;
$auth = new Auth($store, $config);
$token = $auth->createToken($account, ['place'], -1);
$place = [
    'id' => JsonStore::uuid(), 'name' => 'TestPlace',
    'description' => 'A test place', 'visibility' => 'open', 'maturity' => 'unrated',
    'tags' => ['test'], 'domainId' => $domain['id'], 'managers' => ['place-owner'],
    'path' => '/1,2,3/0,0,0,1', 'thumbnail' => null, 'images' => [],
    'currentAttendance' => 0, 'currentImages' => [], 'currentInfo' => '',
    'currentLastUpdateTime' => null, 'currentAPIKeyTokenId' => $token['id'],
    'iPAddrOfFirstContact' => '127.0.0.1', 'whenCreated' => gmdate('c'), 'lastActivity' => null
];
$store->insert('places', $place);
$store->update('places', $place['id'], ['displayName' => 'Legacy duplicate name']);
Maintenance::run($store, $config, null, true);
$place = $store->first('places', static fn(array $p): bool => $p['id'] === $place['id']);
assert($place !== null && !array_key_exists('displayName', $place));

assert(PlaceService::validateName('Place-01.test', 32));
assert(PlaceService::validateName('Place_Name+01', 32));
assert(!PlaceService::validateName('1Place', 32));
assert(!PlaceService::validateName('bad name', 32));
assert(!PlaceService::validateName(str_repeat('A', 33), 32));
assert(PlaceService::validateAddress('/0,0,0/0,0,0,1'));
assert(PlaceService::validateAddress('/-1.5,2,3.25/0,0,0,1'));
assert(PlaceService::validateAddress('192.0.2.10:40102/0,0,0/0,0,0,1'));
assert(!PlaceService::validateAddress('/0,0,0'));
assert(!PlaceService::validateAddress('/0,0,0/0,0,0,1/extra'));
assert(PlaceService::validateDescription(str_repeat('a', 1024)));
assert(!PlaceService::validateDescription(str_repeat('a', 1025)));
assert(PlaceService::validateUrl('https://example.com/image.jpg'));
assert(!PlaceService::validateUrl('javascript:alert(1)'));
assert(PlaceService::validateStringArray(['one', 'two']));
assert(!PlaceService::validateStringArray(['one', 2]));
assert(PlaceService::canManage($account, $place, $domain));
assert(PlaceService::currentApiKey($store, $place) === $token['token']);
$storedToken = $store->first('tokens', static fn(array $t): bool => $t['id'] === $token['id']);
assert($storedToken !== null);
assert(!array_key_exists('token', $storedToken) || $storedToken['token'] === null);
assert(isset($storedToken['tokenHash'], $storedToken['tokenEncrypted']));
assert(PlaceService::currentApiKey($store, $place) === $token['token']);

// Existing plaintext Place keys are migrated when first read after configuration.
$legacyKey = bin2hex(random_bytes(16));
$legacyToken = $store->insert('tokens', [
    'id' => JsonStore::uuid(), 'token' => $legacyKey, 'scope' => ['place'],
    'accountId' => $account['id'], 'expirationTime' => gmdate('c', time() + 3600)
]);
$legacyPlace = $place;
$legacyPlace['id'] = JsonStore::uuid();
$legacyPlace['currentAPIKeyTokenId'] = $legacyToken['id'];
$store->insert('places', $legacyPlace);
assert(PlaceService::currentApiKey($store, $legacyPlace) === $legacyKey);
$migratedToken = $store->first('tokens', static fn(array $t): bool => $t['id'] === $legacyToken['id']);
assert(($migratedToken['token'] ?? null) === null);
assert(isset($migratedToken['tokenHash'], $migratedToken['tokenEncrypted']));
assert(PlaceService::currentApiKey($store, $legacyPlace) === $legacyKey);
assert(PlaceService::fieldValue($store, $place, 'address') === '/1,2,3/0,0,0,1');
assert(PlaceService::fieldValue($store, $place, 'current_attendance') === 7); // falls back to domain
$info = PlaceService::info($store, $place);
assert($info['placeId'] === $place['id']);
assert($info['name'] === 'TestPlace');
assert($info['visibleInPlacelist'] === true); // Existing places default to visible.
assert(PlaceService::fieldValue($store, $place, 'visibleInPlacelist') === true);
assert(!array_key_exists('displayName', $info));
assert(!array_key_exists('displayName', PlaceService::FIELD_MAP));
assert($info['current_attendance'] === 7);
assert($info['domain']['id'] === $domain['id']);

$store->update('places', $place['id'], ['currentAttendance' => 3, 'currentLastUpdateTime' => gmdate('c'), 'visibleInPlacelist' => false]);
$fresh = $store->first('places', static fn(array $p): bool => $p['id'] === $place['id']);
assert(PlaceService::fieldValue($store, $fresh, 'current_attendance') === 3);
assert(PlaceService::fieldValue($store, $fresh, 'visibleInPlacelist') === false);
assert(PlaceService::info($store, $fresh)['visibleInPlacelist'] === false);

foreach (glob($dir . '/*') ?: [] as $path) @unlink($path);
@rmdir($dir);
echo "Place tests passed.\n";

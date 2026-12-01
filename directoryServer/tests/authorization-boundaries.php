<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\Auth;
use OvertePHP\DomainService;
use OvertePHP\JsonStore;
use OvertePHP\PlaceService;

$dir = sys_get_temp_dir() . '/overte-authorization-test-' . bin2hex(random_bytes(4));
$store = new JsonStore($dir);
$config = [
    'owner_token_expire_hours' => 168,
    'domain_token_expire_hours' => 8760,
    'place_api_key_encryption_key' => bin2hex(random_bytes(32))
];
$GLOBALS['overte_php_config'] = $config;
$auth = new Auth($store, $config);

$owner = $store->insert('accounts', ['username' => 'owner-one', 'roles' => ['user']]);
$otherOwner = $store->insert('accounts', ['username' => 'owner-two', 'roles' => ['user']]);
$admin = $store->insert('accounts', ['username' => 'admin-one', 'roles' => ['user', 'admin']]);
$placeManager = $store->insert('accounts', ['username' => 'place-manager', 'roles' => ['user']]);

$domain = DomainService::create($owner, ['label' => 'OwnerDomain'], '127.0.0.1');
$otherDomain = DomainService::create($otherOwner, ['label' => 'OtherDomain'], '127.0.0.2');
$store->insert('domains', $domain);
$store->insert('domains', $otherDomain);

$ownerToken = $auth->createToken($owner, ['owner']);
$domainToken = $auth->createToken($owner, ['domain']);
$otherDomainToken = $auth->createToken($otherOwner, ['domain']);
$placeToken = $auth->createToken($owner, ['place'], -1);

assert(($auth->accountForBearer($ownerToken['token'])['id'] ?? null) === $owner['id']);
assert(($auth->accountForBearer($domainToken['token'])['id'] ?? null) === $owner['id']);

// A Place API key is not a general account credential.
assert($auth->accountForBearer($placeToken['token']) === null);
// It remains usable as the Place-specific secret in the existing API contract.
$place = [
    'id' => JsonStore::uuid(), 'name' => 'OwnerPlace', 'domainId' => $domain['id'],
    'managers' => ['place-manager'], 'currentAPIKeyTokenId' => $placeToken['id']
];
$store->insert('places', $place);
assert(PlaceService::currentApiKey($store, $place) === $placeToken['token']);

// Domain credentials must belong to the authenticated sponsor and have domain scope.
assert(DomainService::canDomain($owner, $domainToken, $domain));
// Sponsorship transfers require an owner-scoped credential; domain credentials are narrower.
assert(DomainService::canManageSponsorship($owner, $ownerToken, $domain));
assert(!DomainService::canManageSponsorship($owner, $domainToken, $domain));
assert(!DomainService::canManageSponsorship($owner, null, $domain)); // API-key-only access
assert(!DomainService::canManageSponsorship($otherOwner, $auth->createToken($otherOwner, ['owner']), $domain));
assert(DomainService::canManageSponsorship($admin, $auth->createToken($admin, ['owner']), $domain));
assert(!DomainService::canDomain($owner, $ownerToken, $domain));
assert(!DomainService::canDomain($owner, $otherDomainToken, $domain));
assert(!DomainService::canDomain($otherOwner, $domainToken, $otherDomain));
assert(!DomainService::canDomain($otherOwner, $otherDomainToken, $domain));
assert(!DomainService::canDomain($admin, $domainToken, $domain));

// Place managers can manage their assigned Place, but cannot manage the Domain itself.
assert(PlaceService::canManage($placeManager, $place, $domain));
assert(!DomainService::canSponsor($placeManager, $domain));
assert(!DomainService::canDomain($placeManager, $domainToken, $domain));

// The sponsor and administrator can manage a Place; unrelated users cannot.
assert(PlaceService::canManage($owner, $place, $domain));
assert(PlaceService::canManage($admin, $place, $domain));
assert(!PlaceService::canManage($otherOwner, $place, $domain));
assert(DomainService::isAdmin($admin));
assert(!DomainService::isAdmin($owner));

foreach (glob($dir . '/*') ?: [] as $path) @unlink($path);
@rmdir($dir);
echo "Authorization boundary tests passed.\\n";

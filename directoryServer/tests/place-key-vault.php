<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use OvertePHP\Auth;
use OvertePHP\JsonStore;
use OvertePHP\PlaceKeyVault;
use OvertePHP\PlaceService;
use RuntimeException;

function expectRuntimeException(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
}

$config = ['place_api_key_encryption_key' => bin2hex(random_bytes(32))];
$wrongConfig = ['place_api_key_encryption_key' => bin2hex(random_bytes(32))];
$plainText = 'place-api-key-' . bin2hex(random_bytes(16));

$first = PlaceKeyVault::encrypt($plainText, $config);
$second = PlaceKeyVault::encrypt($plainText, $config);
assert($first !== $second, 'Encryption must use a fresh nonce for each operation.');
assert(PlaceKeyVault::decrypt($first, $config) === $plainText);
assert(PlaceKeyVault::decrypt($second, $config) === $plainText);

$parts = explode(':', $first);
assert(count($parts) === 4 && $parts[0] === 'v1');
$nonce = base64_decode($parts[1], true);
$tag = base64_decode($parts[2], true);
$cipherText = base64_decode($parts[3], true);
assert($nonce !== false && strlen($nonce) === 12);
assert($tag !== false && strlen($tag) === 16);
assert($cipherText !== false);
assert(!str_contains($first, $plainText));

expectRuntimeException(
    static fn() => PlaceKeyVault::decrypt($first, $wrongConfig),
    'Decrypting with a different key must fail.'
);

$tamperedTag = $tag;
$tamperedTag[0] = chr(ord($tamperedTag[0]) ^ 0x01);
$tamperedPayload = 'v1:' . $parts[1] . ':' . base64_encode($tamperedTag) . ':' . $parts[3];
expectRuntimeException(
    static fn() => PlaceKeyVault::decrypt($tamperedPayload, $config),
    'Tampering with the authentication tag must fail.'
);

$tamperedCipherText = $cipherText;
$tamperedCipherText[0] = chr(ord($tamperedCipherText[0]) ^ 0x01);
$tamperedPayload = 'v1:' . $parts[1] . ':' . $parts[2] . ':' . base64_encode($tamperedCipherText);
expectRuntimeException(
    static fn() => PlaceKeyVault::decrypt($tamperedPayload, $config),
    'Tampering with ciphertext must fail.'
);

expectRuntimeException(
    static fn() => PlaceKeyVault::decrypt('not-a-vault-payload', $config),
    'Malformed encrypted payloads must fail.'
);
expectRuntimeException(
    static fn() => PlaceKeyVault::encrypt($plainText, []),
    'Encryption without a configured key must fail closed.'
);
expectRuntimeException(
    static fn() => PlaceKeyVault::encrypt($plainText, ['place_api_key_encryption_key' => 'invalid']),
    'Encryption with an invalid key must fail closed.'
);

// A legacy plaintext Place key must migrate without breaking bearer-token lookup.
$directory = sys_get_temp_dir() . '/overte-place-vault-test-' . bin2hex(random_bytes(4));
$store = new JsonStore($directory);
$account = $store->insert('accounts', ['username' => 'place-vault-test', 'roles' => ['user']]);
$legacyKey = 'legacy-place-key-' . bin2hex(random_bytes(12));
$legacyToken = $store->insert('tokens', [
    'id' => JsonStore::uuid(),
    'token' => $legacyKey,
    'scope' => ['place'],
    'accountId' => $account['id'],
    'expirationTime' => gmdate('c', time() + 3600),
]);
$place = [
    'id' => JsonStore::uuid(),
    'currentAPIKeyTokenId' => $legacyToken['id'],
];
$GLOBALS['overte_php_config'] = $config;

assert(PlaceService::currentApiKey($store, $place) === $legacyKey);
$migrated = $store->first('tokens', static fn(array $record): bool => ($record['id'] ?? '') === $legacyToken['id']);
assert($migrated !== null);
assert(!array_key_exists('token', $migrated) || $migrated['token'] === null);
assert(isset($migrated['tokenHash'], $migrated['tokenEncrypted']));
assert(hash_equals(hash('sha256', $legacyKey), $migrated['tokenHash']));
assert(PlaceKeyVault::decrypt($migrated['tokenEncrypted'], $config) === $legacyKey);

$auth = new Auth($store, $config);
assert(($auth->tokenForBearer($legacyKey)['id'] ?? null) === $legacyToken['id']);

foreach (glob($directory . '/*') ?: [] as $path) {
    @unlink($path);
}
@rmdir($directory);

echo "Place key vault tests passed.\\n";

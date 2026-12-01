<?php
declare(strict_types=1);

namespace OvertePHP;

use RuntimeException;

final class PlaceKeyVault
{
    private static function key(array $config): string
    {
        $configured = trim((string)($config['place_api_key_encryption_key'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/i', $configured)) {
            throw new RuntimeException(
                'Place API key encryption is not configured. Set place_api_key_encryption_key in config/local.php to 64 hexadecimal characters.'
            );
        }
        return hex2bin($configured);
    }

    public static function encrypt(string $plainText, array $config): string
    {
        $key = self::key($config);
        $nonce = random_bytes(12);
        $tag = '';
        $cipherText = openssl_encrypt($plainText, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipherText === false || strlen($tag) !== 16) {
            throw new RuntimeException('Unable to encrypt Place API key.');
        }
        return 'v1:' . base64_encode($nonce) . ':' . base64_encode($tag) . ':' . base64_encode($cipherText);
    }

    public static function decrypt(string $payload, array $config): string
    {
        $parts = explode(':', $payload);
        if (count($parts) !== 4 || $parts[0] !== 'v1') {
            throw new RuntimeException('Unsupported encrypted Place API key format.');
        }
        $nonce = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $cipherText = base64_decode($parts[3], true);
        if ($nonce === false || strlen($nonce) !== 12 || $tag === false || strlen($tag) !== 16 || $cipherText === false) {
            throw new RuntimeException('Invalid encrypted Place API key data.');
        }
        $plainText = openssl_decrypt($cipherText, 'aes-256-gcm', self::key($config), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plainText === false) {
            throw new RuntimeException('Unable to decrypt Place API key. Check place_api_key_encryption_key.');
        }
        return $plainText;
    }
}

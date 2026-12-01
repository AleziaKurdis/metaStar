<?php
declare(strict_types=1);

namespace OvertePHP;

final class Auth
{
    public function __construct(private JsonStore $store, private array $config) {}

    public function tokenForBearer(string $token): ?array
    {
        $tokenHash = hash('sha256', $token);
        return $this->store->first('tokens', static function (array $record) use ($token, $tokenHash): bool {
            $storedHash = (string)($record['tokenHash'] ?? '');
            if ($storedHash !== '') {
                return hash_equals($storedHash, $tokenHash);
            }

            // Backward compatibility for credentials issued before hash-only storage.
            return hash_equals((string)($record['token'] ?? ''), $token);
        });
    }

    /** Return whether this request supplied an Authorization credential or an enabled query token. */
    public function hasRequestCredential(): bool
    {
        if ($this->authorizationHeader()['value'] !== '') {
            return true;
        }
        return $this->queryAccessTokensEnabled() && trim((string)($_GET['access_token'] ?? '')) !== '';
    }

    /** Return the valid, unexpired token record supplied with this request, including Place-scoped keys. */
    public function currentTokenRecord(): ?array
    {
        $credential = $this->requestToken($this->authorizationHeader());
        $token = trim((string)($credential['token'] ?? ''));
        if ($token === '') {
            return null;
        }
        $record = $this->tokenForBearer($token);
        if (!$record || (strtotime((string)($record['expirationTime'] ?? '1970-01-01')) ?: 0) <= time()) {
            return null;
        }
        return $record;
    }

    private function queryAccessTokensEnabled(): bool
    {
        // Preserve legacy compatibility unless the operator explicitly disables query credentials.
        return ($this->config['allow_query_access_tokens'] ?? true) === true;
    }

    public function accountForBearer(?string $token): ?array
    {
        if (!$token) {
            return null;
        }
        $authToken = $this->tokenForBearer($token);
        if (!$authToken || (strtotime((string)($authToken['expirationTime'] ?? '1970-01-01')) ?: 0) <= time()) {
            return null;
        }

        // Place credentials authorize Place API operations only; they are not user sessions.
        $scopes = is_array($authToken['scope'] ?? null) ? $authToken['scope'] : [];
        if (in_array('place', $scopes, true) && !in_array('owner', $scopes, true)) {
            return null;
        }

        return $this->store->first('accounts', static fn(array $a): bool => ($a['id'] ?? null) === ($authToken['accountId'] ?? null));
    }

    /**
     * Read Authorization consistently across Apache, CGI/FastCGI and LiteSpeed.
     * Returns the value and the server variable/header source without logging it.
     */
    private function authorizationHeader(): array
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'AUTHORIZATION'] as $key) {
            $value = trim((string)($_SERVER[$key] ?? ''));
            if ($value !== '') {
                return ['value' => $value, 'source' => $key];
            }
        }

        foreach (['getallheaders', 'apache_request_headers'] as $function) {
            if (!function_exists($function)) {
                continue;
            }
            $headers = $function();
            if (!is_array($headers)) {
                continue;
            }
            foreach ($headers as $name => $value) {
                if (strcasecmp((string)$name, 'Authorization') === 0 && trim((string)$value) !== '') {
                    return ['value' => trim((string)$value), 'source' => $function . ':Authorization'];
                }
            }
        }

        return ['value' => '', 'source' => 'none'];
    }

    /** Extract the credential using the legacy raw-token fallback as well. */
    private function requestToken(array $header): array
    {
        $value = (string)$header['value'];
        if ($value !== '') {
            if (preg_match('/^Bearer\s+(.+)$/i', $value, $matches)) {
                return ['token' => trim($matches[1]), 'source' => $header['source'], 'scheme' => 'Bearer'];
            }
            return ['token' => $value, 'source' => $header['source'], 'scheme' => 'non-Bearer'];
        }

        $queryToken = $this->queryAccessTokensEnabled() ? trim((string)($_GET['access_token'] ?? '')) : '';
        if ($queryToken !== '') {
            return ['token' => $queryToken, 'source' => 'query:access_token', 'scheme' => 'query'];
        }
        return ['token' => '', 'source' => 'none', 'scheme' => 'none'];
    }

    public function currentAccount(): ?array
    {
        $token = $this->currentTokenRecord();
        $account = null;
        if ($token) {
            // Place credentials authorize Place API operations only; they are not user sessions.
            $scopes = is_array($token['scope'] ?? null) ? $token['scope'] : [];
            if (!in_array('place', $scopes, true) || in_array('owner', $scopes, true)) {
                $account = $this->store->first('accounts', static fn(array $a): bool => ($a['id'] ?? null) === ($token['accountId'] ?? null));
            }
        }

        // This records the result and safe metadata only; no credential value is retained.
        Logger::auth($this->config, 'authentication_check', [
            'authenticated' => $account !== null,
            'diagnostics' => $this->authenticationDiagnostics(),
        ]);
        return $account;
    }

    /** Safe diagnostics for authentication failures. Never returns the token itself. */
    public function authenticationDiagnostics(): array
    {
        $header = $this->authorizationHeader();
        $credential = $this->requestToken($header);
        $token = $credential['token'];
        $record = null;
        if ($token !== '') {
            $record = $this->tokenForBearer($token);
        }
        $expiration = $record ? (strtotime((string)($record['expirationTime'] ?? '1970-01-01')) ?: 0) : 0;
        $account = $token !== '' ? $this->accountForBearer($token) : null;

        return [
            'authorization_header_present' => $header['value'] !== '',
            'authorization_source' => $header['source'],
            'credential_source' => $credential['source'],
            'credential_scheme' => $credential['scheme'],
            'credential_present' => $token !== '',
            'credential_length' => strlen($token),
            'matching_token_record' => $record !== null,
            'token_expired' => $record !== null && $expiration <= time(),
            'account_record_found' => $account !== null,
        ];
    }

    public function createToken(array $account, array $scopes, int $expireHours = 0): array
    {
        $allowed = ['owner', 'domain', 'place'];
        $scopes = array_values(array_intersect($scopes, $allowed));
        $now = time();
        $domain = in_array('domain', $scopes, true);
        $hours = $expireHours === 0
            ? (int)($domain ? $this->config['domain_token_expire_hours'] : $this->config['owner_token_expire_hours'])
            : max(1, min(1000000, $expireHours));
        $expiration = $expireHours === -1 ? gmmktime(0, 0, 0, 1, 1, 2400) : $now + $hours * 3600;
        $accessToken = JsonStore::uuid();
        $refreshToken = JsonStore::uuid();
        $token = [
            'id' => JsonStore::uuid(),
            'refreshTokenHash' => hash('sha256', $refreshToken),
            'scope' => $scopes,
            'accountId' => $account['id'],
            'whenCreated' => gmdate('c', $now),
            'expirationTime' => gmdate('c', $expiration)
        ];

        // Place API keys remain retrievable for the legacy API contract, but only
        // their hash and authenticated ciphertext are persisted.
        $token['tokenHash'] = hash('sha256', $accessToken);
        if (in_array('place', $scopes, true)) {
            $token['tokenEncrypted'] = PlaceKeyVault::encrypt($accessToken, $this->config);
        }
        $stored = $this->store->insert('tokens', $token);

        // Return the raw credentials only to the issuing request; never persist them.
        $stored['token'] = $accessToken;
        $stored['refreshToken'] = $refreshToken;
        return $stored;
    }

    public function tokenForRefresh(string $refreshToken): ?array
    {
        $refreshTokenHash = hash('sha256', $refreshToken);
        return $this->store->first('tokens', static function (array $record) use ($refreshToken, $refreshTokenHash): bool {
            $storedHash = (string)($record['refreshTokenHash'] ?? '');
            if ($storedHash !== '') {
                return hash_equals($storedHash, $refreshTokenHash);
            }

            // Backward compatibility for refresh credentials issued before hash-only storage.
            return hash_equals((string)($record['refreshToken'] ?? ''), $refreshToken);
        });
    }

    public function revokeToken(array $token): bool
    {
        return $this->store->delete('tokens', (string)$token['id']);
    }

    public static function passwordMatches(array $account, string $password): bool
    {
        $salt = (string)($account['passwordSalt'] ?? '');
        $expected = (string)($account['passwordHash'] ?? '');
        if ($salt === '' || $expected === '') {
            return false;
        }
        // Exact Iamus format: HMAC-SHA512(password, salt), hexadecimal digest.
        return hash_equals($expected, hash_hmac('sha512', $password, $salt));
    }

    public static function oauthBody(array $account, array $token): array
    {
        $created = strtotime((string)$token['whenCreated']);
        $expires = strtotime((string)$token['expirationTime']);
        return [
            'access_token' => $token['token'],
            'token_type' => 'Bearer',
            'expires_in' => max(0, $expires - $created),
            'refresh_token' => $token['refreshToken'],
            'scope' => $token['scope'][0] ?? 'owner',
            'created_at' => $created,
            'account_id' => $account['id'],
            'account_name' => $account['username'],
            'account_roles' => $account['roles'] ?? ['user']
        ];
    }
}

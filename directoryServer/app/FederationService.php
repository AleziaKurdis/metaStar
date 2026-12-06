<?php
declare(strict_types=1);

namespace OvertePHP;

use RuntimeException;

final class FederationService
{
    /**
     * Heartbeat entry point for federation propagation.
     * Maintain this server's own entry before running the timed remote propagation.
     */
    public static function propagationProcess(JsonStore $store, array $config, ?int $now = null): array
    {
        $result = self::manageCurrentDirectory($store, $config, $now);
        self::TimerLoopPropagation($store, $config, $now);
        return $result;
    }

    /**
     * Run federation propagation with production intervals fixed at ten minutes
     * and six hours. Short intervals are honored only when debug mode is enabled
     * on a test installation. The optional transport is a test seam.
     *
     * Expected peer response:
     *   {"status":"success","data":{"federation":[...]}}
     * or {"status":"distrust","message":"..."}
     */
    public static function TimerLoopPropagation(
        JsonStore $store,
        array $config,
        ?int $now = null,
        ?callable $transport = null,
        ?callable $referralTransport = null
    ): array {
        $now ??= time();
        $currentNode = rtrim(DomainService::metaverseBaseUrl($config), '/');
        if ($currentNode === '') {
            throw new RuntimeException('The current Directory Server URL is not configured.');
        }
        $transport ??= static fn(string $url, string $node): array => self::fetchPropagation($url, $node);
        $referralTransport ??= static fn(string $url): array => self::fetchReferralUrls($url);
        $allowTestIntervals = !empty($config['debug']['enabled']);
        $globalInterval = $allowTestIntervals
            ? max(1, (int)($config['federation_propagation_interval_seconds'] ?? 600))
            : 600;
        $peerInterval = $allowTestIntervals
            ? max(1, (int)($config['federation_peer_interval_seconds'] ?? 21600))
            : 21600;

        // Claim the global timer atomically so simultaneous heartbeats cannot
        // launch duplicate propagation runs.
        if (!$store->claimTimestamp('federation_state', 'timers', 'processingTime', $now, $globalInterval, [
            'processingTime' => 0,
            'referralCheckLastProcessingTime' => 0,
        ])) {
            return ['timer' => 'waiting', 'federation_peer' => 'skipped', 'referrals' => 'waiting'];
        }

        $result = ['timer' => 'processed', 'federation_peer' => 'none', 'referrals' => 'waiting'];


        $state = self::getPropagationState($store);
        $referralCheckTime = (int)($state['referralCheckLastProcessingTime'] ?? 0);
        if (($now - $referralCheckTime) > $peerInterval) {
            // A successful Referral API response is the only evidence used to
            // change reciprocity. Network/API failures leave the current status intact.
            foreach ($store->all('federation_referrals') as $referral) {
                $url = (string)($referral['url'] ?? '');
                $trustStatus = (string)($referral['trustStatus'] ?? 'trusted');
                if ($url === '' || $trustStatus === 'distrusted') {
                    continue;
                }
                try {
                    $published = $referralTransport($url);
                } catch (\Throwable $error) {
                    continue;
                }
                if (($published['status'] ?? '') !== 'success' ||
                    !isset($published['data']['referrals']) || !is_array($published['data']['referrals'])) {
                    continue;
                }
                $isReciprocal = false;
                foreach ($published['data']['referrals'] as $publishedUrl) {
                    if (!is_string($publishedUrl)) {
                        continue;
                    }
                    try {
                        if (self::normalizeReferralUrl($publishedUrl) === $currentNode) {
                            $isReciprocal = true;
                            break;
                        }
                    } catch (\Throwable $error) {
                        continue;
                    }
                }
                if ($isReciprocal && $trustStatus === 'non-reciprocal') {
                    $store->update('federation_referrals', (string)$referral['id'], [
                        'trustStatus' => 'trusted',
                        'whenModified' => gmdate('c', $now),
                    ]);
                } elseif (!$isReciprocal && $trustStatus === 'trusted') {
                    $store->update('federation_referrals', (string)$referral['id'], [
                        'trustStatus' => 'non-reciprocal',
                        'whenModified' => gmdate('c', $now),
                    ]);
                    self::removeFederationNode($store, $url);
                }
            }

            // Only reciprocal referrals are allowed to exchange federation data.
            foreach ($store->all('federation_referrals') as $referral) {
                $url = (string)($referral['url'] ?? '');
                if ($url === '' || ($referral['trustStatus'] ?? 'trusted') !== 'trusted') {
                    continue;
                }
                try {
                    $response = $transport($url, $currentNode);
                } catch (\Throwable $error) {
                    continue;
                }
                if (($response['status'] ?? '') === 'success' && isset($response['data']['federation']) &&
                    is_array($response['data']['federation'])) {
                    $remoteReferralUrls = null;
                    try {
                        $referralResponse = $referralTransport($url);
                        if (($referralResponse['status'] ?? '') === 'success' &&
                            isset($referralResponse['data']['referrals']) &&
                            is_array($referralResponse['data']['referrals'])) {
                            $remoteReferralUrls = $referralResponse['data']['referrals'];
                        }
                    } catch (\\Throwable $error) {
                        // Do not prune on an unavailable Referral API.
                    }
                    self::mergeIncomingFederation($store, $response['data']['federation'], $now, $currentNode, $remoteReferralUrls);
                }
            }
            $store->update('federation_state', 'timers', [
                'processingTime' => $now,
                'referralCheckLastProcessingTime' => $now,
            ]);
            $result['referrals'] = 'processed';
        }

        foreach ($store->all('federation') as $directoryServer) {
            $node = (string)($directoryServer['node'] ?? '');
            if ($node === '' || $node === $currentNode || self::isBlockedReferralNode($store, $node)) {
                continue;
            }
            $lastProcessed = (int)($directoryServer['lastProcessedTime'] ?? 0);
            if (($now - $lastProcessed) <= $peerInterval) {
                continue;
            }
            try {
                $response = $transport($node, $currentNode);
            } catch (\Throwable $error) {
                continue;
            }
            if (($response['status'] ?? '') !== 'success' || !isset($response['data']['federation']) ||
                !is_array($response['data']['federation'])) {
                continue;
            }
            $remoteReferralUrls = null;
            try {
                $referralResponse = $referralTransport($node);
                if (($referralResponse['status'] ?? '') === 'success' &&
                    isset($referralResponse['data']['referrals']) &&
                    is_array($referralResponse['data']['referrals'])) {
                    $remoteReferralUrls = $referralResponse['data']['referrals'];
                }
            } catch (\\Throwable $error) {
                // Do not prune on an unavailable Referral API.
            }
            self::mergeIncomingFederation($store, $response['data']['federation'], $now, $currentNode, $remoteReferralUrls);
            if (!empty($directoryServer['id'])) {
                $store->update('federation', (string)$directoryServer['id'], ['lastProcessedTime' => $now]);
            }
            $result['federation_peer'] = 'processed';
            break;
        }
        return $result;
    }

    private static function getPropagationState(JsonStore $store): array
    {
        $state = $store->first('federation_state', static fn(array $record): bool => ($record['id'] ?? '') === 'timers');
        if ($state !== null) {
            return $state;
        }
        try {
            return $store->insert('federation_state', [
                'id' => 'timers',
                'processingTime' => 0,
                'referralCheckLastProcessingTime' => 0,
            ]);
        } catch (\Throwable $error) {
            $state = $store->first('federation_state', static fn(array $record): bool => ($record['id'] ?? '') === 'timers');
            if ($state !== null) {
                return $state;
            }
            throw $error;
        }
    }

    private static function mergeIncomingFederation(
        JsonStore $store,
        array $incoming,
        int $now,
        string $currentNode,
        ?array $remoteReferralUrls
    ): void {
        $incomingNodes = [];
        foreach ($incoming as $entry) {
            if (!is_array($entry) || !isset($entry['node']) || !is_string($entry['node'])) {
                continue;
            }
            try {
                $node = self::normalizeReferralUrl($entry['node']);
            } catch (\\Throwable $error) {
                continue;
            }
            $incomingNodes[$node] = true;
            // A locally distrusted or non-reciprocal referral must not be
            // reintroduced by a peer's Federation List response.
            if (self::isBlockedReferralNode($store, $node)) {
                continue;
            }
            $existing = $store->first('federation', static fn(array $record): bool => ($record['node'] ?? '') === $node);
            $publicFields = [
                'node' => $node,
                'name' => (string)($entry['name'] ?? ''),
                'description' => (string)($entry['description'] ?? ''),
                'default_place' => (string)($entry['default_place'] ?? ''),
            ];
            $incomingModified = strtotime((string)($entry['whenModified'] ?? '')) ?: 0;
            if ($existing === null) {
                $store->insert('federation', array_merge(
                    ['id' => JsonStore::uuid()],
                    $publicFields,
                    [
                        'whenModified' => $incomingModified > 0 ? gmdate('c', $incomingModified) : gmdate('c', $now),
                        'lastProcessedTime' => $now,
                    ]
                ));
                continue;
            }
            $localModified = strtotime((string)($existing['whenModified'] ?? '')) ?: 0;
            if ($incomingModified > $localModified) {
                $store->update('federation', (string)$existing['id'], array_merge($publicFields, [
                    'whenModified' => gmdate('c', $incomingModified),
                ]));
            }
        }

        // Pruning is safe only after the peer's Referral API was successfully
        // read. A temporary API/network failure must never empty the local list.
        if ($remoteReferralUrls === null) {
            return;
        }

        $keepNodes = [$currentNode => true];
        foreach ($store->all('federation_referrals') as $referral) {
            if (($referral['trustStatus'] ?? 'trusted') !== 'trusted') {
                continue;
            }
            $url = $referral['url'] ?? null;
            if (!is_string($url) || $url === '') {
                continue;
            }
            try {
                $keepNodes[self::normalizeReferralUrl($url)] = true;
            } catch (\\Throwable $error) {
                continue;
            }
        }
        foreach ($remoteReferralUrls as $url) {
            if (!is_string($url) || $url === '') {
                continue;
            }
            try {
                $keepNodes[self::normalizeReferralUrl($url)] = true;
            } catch (\\Throwable $error) {
                continue;
            }
        }

        foreach ($store->all('federation') as $localEntry) {
            $localNode = $localEntry['node'] ?? null;
            if (!is_string($localNode) || empty($localEntry['id'])) {
                continue;
            }
            try {
                $normalizedLocalNode = self::normalizeReferralUrl($localNode);
            } catch (\\Throwable $error) {
                continue;
            }
            if (self::isBlockedReferralNode($store, $normalizedLocalNode) ||
                (!isset($incomingNodes[$normalizedLocalNode]) && !isset($keepNodes[$normalizedLocalNode]))) {
                $store->delete('federation', (string)$localEntry['id']);
            }
        }
    }

    private static function isBlockedReferralNode(JsonStore $store, string $node): bool
    {
        try {
            $normalizedNode = self::normalizeReferralUrl($node);
        } catch (\Throwable $error) {
            return false;
        }

        foreach ($store->all('federation_referrals') as $referral) {
            if (!in_array(($referral['trustStatus'] ?? 'trusted'), ['distrusted', 'non-reciprocal'], true)) {
                continue;
            }
            $url = $referral['url'] ?? null;
            if (!is_string($url) || $url === '') {
                continue;
            }
            try {
                if (self::normalizeReferralUrl($url) === $normalizedNode) {
                    return true;
                }
            } catch (\Throwable $error) {
                continue;
            }
        }
        return false;
    }

    private static function removeFederationNode(JsonStore $store, string $url): void
    {
        try {
            $node = self::normalizeReferralUrl($url);
        } catch (\Throwable $error) {
            return;
        }
        foreach ($store->all('federation') as $entry) {
            if (($entry['node'] ?? '') === $node && !empty($entry['id'])) {
                $store->delete('federation', (string)$entry['id']);
            }
        }
    }

    /**
     * Check a referral immediately against the remote server's published
     * trusted referrals. Returns true/false for a successful check and throws
     * when the remote endpoint cannot provide a reliable answer.
     */
    public static function verifyReferralReciprocity(
        JsonStore $store,
        string $url,
        string $currentNode,
        ?int $now = null,
        ?callable $referralTransport = null
    ): bool {
        $now ??= time();
        $normalizedUrl = self::normalizeReferralUrl($url);
        $normalizedCurrentNode = self::normalizeReferralUrl($currentNode);
        $referralTransport ??= static fn(string $remoteUrl): array => self::fetchReferralUrls($remoteUrl);
        $published = $referralTransport($normalizedUrl);
        $isReciprocal = false;
        foreach ($published['data']['referrals'] as $publishedUrl) {
            if (!is_string($publishedUrl)) {
                continue;
            }
            try {
                if (self::normalizeReferralUrl($publishedUrl) === $normalizedCurrentNode) {
                    $isReciprocal = true;
                    break;
                }
            } catch (\Throwable $error) {
                continue;
            }
        }

        foreach ($store->all('federation_referrals') as $referral) {
            if (empty($referral['id']) || !is_string($referral['url'] ?? null)) {
                continue;
            }
            try {
                if (self::normalizeReferralUrl($referral['url']) !== $normalizedUrl) {
                    continue;
                }
            } catch (\Throwable $error) {
                continue;
            }
            $store->update('federation_referrals', (string)$referral['id'], [
                'trustStatus' => $isReciprocal ? 'trusted' : 'non-reciprocal',
                'whenModified' => gmdate('c', $now),
            ]);
            break;
        }

        if (!$isReciprocal) {
            self::removeFederationNode($store, $normalizedUrl);
        }
        return $isReciprocal;
    }

    private static function fetchReferralUrls(string $url): array
    {
        $url = self::normalizeReferralUrl($url);
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required to check referral reciprocity.');
        }
        $host = (string)parse_url($url, PHP_URL_HOST);
        $addresses = gethostbynamel($host);
        $publicAddresses = [];
        foreach (is_array($addresses) ? $addresses : [] as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $publicAddresses[] = $address;
            }
        }
        if (!$publicAddresses) {
            throw new RuntimeException('The referral hostname did not resolve to a public IPv4 address.');
        }
        $curl = curl_init($url . '/api/v1/federation/referral');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_RESOLVE => array_map(static fn(string $ip): string => $host . ':443:' . $ip, $publicAddresses),
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($body) || $status !== 200) {
            throw new RuntimeException('Referral reciprocity request failed' . ($error !== '' ? ': ' . $error : '.'));
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || ($decoded['status'] ?? '') !== 'success' ||
            !isset($decoded['data']['referrals']) || !is_array($decoded['data']['referrals'])) {
            throw new RuntimeException('The referral server returned an invalid referral API response.');
        }
        return $decoded;
    }

    private static function fetchPropagation(string $url, string $currentNode): array
    {
        $url = self::normalizeReferralUrl($url);
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required for federation propagation.');
        }
        $host = (string)parse_url($url, PHP_URL_HOST);
        $addresses = gethostbynamel($host);
        $publicAddresses = [];
        foreach (is_array($addresses) ? $addresses : [] as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $publicAddresses[] = $address;
            }
        }
        if (!$publicAddresses) {
            throw new RuntimeException('The federation hostname did not resolve to a public IPv4 address.');
        }
        $curl = curl_init($url . '/api/v1/federation/propagation');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['node' => $currentNode], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_RESOLVE => array_map(static fn(string $ip): string => $host . ':443:' . $ip, $publicAddresses),
        ]);
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($body) || $status !== 200) {
            throw new RuntimeException('Federation propagation request failed' . ($error !== '' ? ': ' . $error : '.'));
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || !isset($decoded['status']) || !is_string($decoded['status'])) {
            throw new RuntimeException('The federation peer returned an invalid response.');
        }
        return $decoded;
    }

    /**
     * Insert or refresh the local Directory Server entry.
     * The timestamp changes only when one of the advertised fields changes.
     */
    public static function manageCurrentDirectory(JsonStore $store, array $config, ?int $now = null): array
    {
        $now ??= time();
        $current = [
            'node' => rtrim(DomainService::metaverseBaseUrl($config), '/'),
            'name' => (string)($config['metaverse_name'] ?? ''),
            'description' => (string)($config['metaverse_description'] ?? ''),
            'default_place' => (string)($config['default_place'] ?? ''),
        ];
        if ($current['node'] === '') {
            throw new RuntimeException('The current Directory Server URL is not configured.');
        }

        $existing = $store->first('federation', static fn(array $entry): bool => ($entry['node'] ?? '') === $current['node']);
        if ($existing === null) {
            $record = array_merge(['id' => JsonStore::uuid()], $current, [
                'whenModified' => gmdate('c', $now),
            ]);
            $store->insert('federation', $record);
            return ['action' => 'added', 'entry' => $record];
        }

        $changed = false;
        foreach ($current as $field => $value) {
            if ((string)($existing[$field] ?? '') !== $value) {
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return ['action' => 'unchanged', 'entry' => $existing];
        }

        $updated = $store->update('federation', (string)$existing['id'], array_merge($current, [
            'whenModified' => gmdate('c', $now),
        ]));
        return ['action' => 'updated', 'entry' => $updated ?? array_merge($existing, $current)];
    }

    /**
     * Public federation data deliberately excludes local storage IDs and timestamps.
     */
    public static function publicFederationList(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !isset($entry['node']) || !is_string($entry['node']) || trim($entry['node']) === '') {
                continue;
            }
            $result[] = [
                'node' => (string)$entry['node'],
                'name' => (string)($entry['name'] ?? ''),
                'description' => (string)($entry['description'] ?? ''),
                'default_place' => (string)($entry['default_place'] ?? ''),
            ];
        }
        return $result;
    }
    /**
     * Check whether a propagation request claims a Directory Server URL
     * already known through the local Federation List or configured Referrals.
     * This is membership-based trust, not cryptographic sender authentication.
     */
    public static function isTrustedPropagationNode(JsonStore $store, string $node): bool
    {
        try {
            $normalizedNode = self::normalizeReferralUrl($node);
        } catch (\Throwable $error) {
            return false;
        }

        // Explicit distrust takes precedence over any stale Federation List entry.
        if (self::isBlockedReferralNode($store, $normalizedNode)) {
            return false;
        }

        foreach ($store->all('federation') as $entry) {
            $knownNode = $entry['node'] ?? null;
            if (!is_string($knownNode) || $knownNode === '') {
                continue;
            }
            try {
                if (self::normalizeReferralUrl($knownNode) === $normalizedNode) {
                    return true;
                }
            } catch (\Throwable $error) {
                continue;
            }
        }

        foreach ($store->all('federation_referrals') as $referral) {
            $knownUrl = $referral['url'] ?? null;
            if (!is_string($knownUrl) || $knownUrl === '') {
                continue;
            }
            try {
                if (self::normalizeReferralUrl($knownUrl) === $normalizedNode) {
                    return true;
                }
            } catch (\Throwable $error) {
                continue;
            }
        }

        return false;
    }

    /**
     * Federation data shared with trusted peers. Timestamps describe shared
     * metadata freshness; local synchronization state is deliberately omitted.
     */
    public static function propagationFederationList(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !isset($entry['node']) || !is_string($entry['node']) || trim($entry['node']) === '') {
                continue;
            }
            $result[] = [
                'node' => (string)$entry['node'],
                'name' => (string)($entry['name'] ?? ''),
                'description' => (string)($entry['description'] ?? ''),
                'default_place' => (string)($entry['default_place'] ?? ''),
                'whenModified' => (string)($entry['whenModified'] ?? ''),
            ];
        }
        return $result;
    }

    public static function normalizeReferralUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048) {
            throw new RuntimeException('Enter a valid Directory Server URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' ||
            empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['port']) && (int)$parts['port'] !== 443)) {
            throw new RuntimeException('Referral URLs must use HTTPS on the standard port, without credentials, query strings or fragments.');
        }
        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Referral URLs must use a public DNS hostname.');
        }
        $path = rtrim((string)($parts['path'] ?? ''), '/');
        if (str_contains($path, '..') || str_contains($path, chr(92))) {
            throw new RuntimeException('The referral URL path is invalid.');
        }
        return 'https://' . $host . $path;
    }

    /**
     * Return configured referrals except those explicitly distrusted. Non-reciprocal URLs
     * remain visible so the other server can discover the relationship and restore reciprocity.
     * Local referral metadata such as IDs and creation timestamps is not exposed.
     */
    public static function publicReferralUrls(array $referrals): array
    {
        $urls = [];
        foreach ($referrals as $referral) {
            if (!is_array($referral)) {
                continue;
            }
            $url = $referral['url'] ?? null;
            if (is_string($url) && trim($url) !== '' && ($referral['trustStatus'] ?? 'trusted') !== 'distrusted') {
                $urls[] = $url;
            }
        }
        return array_values(array_unique($urls));
    }

    /**
     * Prevent this Directory Server from being added as its own federation referral.
     * Compare canonical HTTPS host and deployment path, ignoring a trailing slash
     * and the explicitly default HTTPS port.
     */
    public static function isCurrentDirectoryServer(string $referralUrl, array $config): bool
    {
        $referral = parse_url(self::normalizeReferralUrl($referralUrl));
        $currentUrl = trim(DomainService::metaverseBaseUrl($config));
        $current = parse_url($currentUrl);
        if (!is_array($referral) || !is_array($current) || empty($current['host'])) {
            return false;
        }

        $currentScheme = strtolower((string)($current['scheme'] ?? ''));
        if ($currentScheme !== 'https') {
            return false;
        }

        $referralHost = strtolower(rtrim((string)$referral['host'], '.'));
        $currentHost = strtolower(rtrim((string)$current['host'], '.'));
        $referralPort = (int)($referral['port'] ?? 443);
        $currentPort = (int)($current['port'] ?? 443);
        $referralPath = rtrim((string)($referral['path'] ?? ''), '/');
        $currentPath = rtrim((string)($current['path'] ?? ''), '/');

        return $referralHost === $currentHost
            && $referralPort === $currentPort
            && $referralPath === $currentPath;
    }

    public static function fetchMetaverseInfo(string $url): array
    {
        $url = self::normalizeReferralUrl($url);
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required to contact referral servers.');
        }
        $host = (string)parse_url($url, PHP_URL_HOST);
        $addresses = gethostbynamel($host);
        if (!is_array($addresses) || !$addresses) {
            throw new RuntimeException('The referral hostname did not resolve to an IPv4 address.');
        }
        $publicAddresses = [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $publicAddresses[] = $address;
            }
        }
        if (!$publicAddresses) {
            throw new RuntimeException('The referral hostname resolves only to private or reserved addresses.');
        }
        $curl = curl_init($url . '/api/v1/metaverse_info');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_RESOLVE => array_map(static fn(string $ip): string => $host . ':443:' . $ip, $publicAddresses),
        ]);
        $response = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($response) || $status !== 200) {
            throw new RuntimeException('Unable to retrieve metaverse information from the referral server' . ($error !== '' ? ': ' . $error : '.'));
        }
        $decoded = json_decode($response, true);
        $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;
        if (($decoded['status'] ?? '') !== 'success' || !is_array($data) ||
            !isset($data['metaverse_name']) || !is_string($data['metaverse_name'])) {
            throw new RuntimeException('The referral server returned an invalid metaverse_info response.');
        }
        return $data;
    }
}

<?php
declare(strict_types=1);

namespace OvertePHP;

use RuntimeException;

final class FederationService
{
    /**
     * Heartbeat entry point for federation propagation.
     * The first stage maintains this Directory Server's own Federation List record.
     * TimerLoopPropagation will be added as the next stage.
     */
    public static function propagationProcess(JsonStore $store, array $config, ?int $now = null): array
    {
        return self::manageCurrentDirectory($store, $config, $now);
    }

    /**
     * Deterministic ordering value: sum of the ASCII byte values in the URL.
     */
    public static function sequenceForNode(string $node): int
    {
        $sequence = 0;
        foreach (str_split($node) as $character) {
            $sequence += ord($character);
        }
        return $sequence;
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
        $sequence = self::sequenceForNode($current['node']);
        if ($current['node'] === '') {
            throw new RuntimeException('The current Directory Server URL is not configured.');
        }

        $existing = $store->first('federation', static fn(array $entry): bool => ($entry['node'] ?? '') === $current['node']);
        if ($existing === null) {
            $record = array_merge(['id' => JsonStore::uuid()], $current, [
                'sequence' => $sequence,
                'whenModified' => gmdate('c', $now),
            ]);
            $store->insert('federation', $record);
            return ['action' => 'added', 'entry' => $record];
        }

        // Backfill sequence for records created before this field was introduced.
        // This internal index does not represent a change to the advertised metadata.
        if ((int)($existing['sequence'] ?? -1) !== $sequence) {
            $store->update('federation', (string)$existing['id'], ['sequence' => $sequence]);
            $existing['sequence'] = $sequence;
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
     * Return a circular, sequence-ordered window centered on this Directory Server.
     * The internal sequence and storage metadata are never exposed publicly.
     */
    public static function publicFederationList(array $entries, string $currentNode, int $radius = 10): array
    {
        $entries = array_values(array_filter($entries, static fn($entry): bool =>
            is_array($entry) && isset($entry['node']) && is_string($entry['node']) && trim($entry['node']) !== ''
        ));

        usort($entries, static function (array $a, array $b): int {
            $sequenceA = (int)($a['sequence'] ?? self::sequenceForNode((string)$a['node']));
            $sequenceB = (int)($b['sequence'] ?? self::sequenceForNode((string)$b['node']));
            $bySequence = $sequenceA <=> $sequenceB;
            return $bySequence !== 0 ? $bySequence : strcmp((string)$a['node'], (string)$b['node']);
        });

        $count = count($entries);
        if ($count === 0 || $radius >= intdiv($count, 2)) {
            return self::publicFederationEntries($entries);
        }

        $currentIndex = null;
        foreach ($entries as $index => $entry) {
            if ((string)$entry['node'] === $currentNode) {
                $currentIndex = $index;
                break;
            }
        }

        // The local entry is normally maintained by the heartbeat process.
        // If it is absent, avoid returning an arbitrary partial federation window.
        if ($currentIndex === null) {
            return self::publicFederationEntries($entries);
        }

        $window = [];
        for ($offset = -$radius; $offset <= $radius; $offset++) {
            $index = ($currentIndex + $offset + $count) % $count;
            $window[] = $entries[$index];
        }

        return self::publicFederationEntries($window);
    }

    /**
     * Strip internal fields from Federation List records before public output.
     */
    private static function publicFederationEntries(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            $result[] = [
                'node' => (string)$entry['node'],
                'name' => (string)($entry['name'] ?? ''),
                'description' => (string)($entry['description'] ?? ''),
                'default_place' => (string)($entry['default_place'] ?? ''),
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
     * Return only the distinct, non-empty referral URLs for public discovery.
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
            if (is_string($url) && trim($url) !== '') {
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

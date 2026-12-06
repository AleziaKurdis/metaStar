<?php
declare(strict_types=1);

namespace OvertePHP;

use RuntimeException;

final class FederationNotificationService
{
    private const REQUEST_TYPE = 'federationReferralNotification';
    private const COOLDOWN_SECONDS = 86400;

    /** Send a referral request to the remote Directory Server. */
    public static function notifyRemote(string $remoteUrl, array $config): array
    {
        $remoteUrl = FederationService::normalizeReferralUrl($remoteUrl);
        if (!function_exists('curl_init')) {
            return ['sent' => false, 'message' => 'PHP cURL is not available.'];
        }

        $payload = [
            'node' => FederationService::normalizeReferralUrl(DomainService::metaverseBaseUrl($config)),
            'name' => trim((string)($config['metaverse_name'] ?? '')),
            'description' => trim((string)($config['metaverse_description'] ?? '')),
            'default_place' => trim((string)($config['default_place'] ?? '')),
        ];
        $curl = curl_init($remoteUrl . '/api/v1/federation/referral-request');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $responseBody = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($responseBody === false || $status < 200 || $status >= 300) {
            return ['sent' => false, 'message' => $error !== '' ? $error : 'Remote Directory Server returned HTTP ' . $status . '.'];
        }
        $response = json_decode((string)$responseBody, true);
        if (!is_array($response) || ($response['status'] ?? '') !== 'success') {
            return ['sent' => false, 'message' => (string)($response['message'] ?? 'Remote Directory Server did not accept the notification.')];
        }
        return [
            'sent' => true,
            'message' => (string)($response['data']['message'] ?? 'Notification sent to the remote Directory Server.')
        ];
    }

    /** Receive a public referral request and notify every administrator with a valid email. */
    public static function receive(JsonStore $store, array $config, array $body, string $remoteIp): array
    {
        if (empty($config['email_enabled'])) {
            throw new RuntimeException('Email notifications are not enabled on this Directory Server.');
        }

        $node = $body['node'] ?? null;
        if (!is_string($node) || trim($node) === '') {
            throw new RuntimeException('A valid requesting Directory Server URL is required.');
        }
        $node = FederationService::normalizeReferralUrl($node);
        if (FederationService::isCurrentDirectoryServer($node, $config)) {
            throw new RuntimeException('A Directory Server cannot send a referral request to itself.');
        }

        // Rate-limit by source IP as well as requester URL. Do not trust the
        // supplied node value as an authentication credential.
        $now = time();
        $ipHash = hash('sha256', $remoteIp !== '' ? $remoteIp : 'unknown');
        $ipRecent = $store->find('requests', static fn(array $r): bool =>
            ($r['requestType'] ?? '') === self::REQUEST_TYPE &&
            ($r['sourceIpHash'] ?? '') === $ipHash &&
            (strtotime((string)($r['whenCreated'] ?? '')) ?: 0) > $now - 3600
        );
        if (count($ipRecent) >= 10) {
            throw new RuntimeException('Too many referral notifications from this source. Please try again later.');
        }

        $existing = $store->first('requests', static fn(array $r): bool =>
            ($r['requestType'] ?? '') === self::REQUEST_TYPE &&
            ($r['requestingNode'] ?? '') === $node
        );
        $lastSent = $existing ? (strtotime((string)($existing['whenCreated'] ?? '')) ?: 0) : 0;
        if ($lastSent > $now - self::COOLDOWN_SECONDS) {
            return ['notified' => false, 'cooldown' => true, 'message' => 'The administrators were notified recently. Please wait before sending another request.'];
        }

        $admins = $store->find('accounts', static fn(array $account): bool =>
            in_array('admin', is_array($account['roles'] ?? null) ? $account['roles'] : [], true) &&
            filter_var(trim((string)($account['email'] ?? '')), FILTER_VALIDATE_EMAIL)
        );
        if (!$admins) {
            throw new RuntimeException('No administrator with a valid email address is configured.');
        }

        $name = self::cleanText((string)($body['name'] ?? ''), 120);
        $description = self::cleanText((string)($body['description'] ?? ''), 500);
        $defaultPlace = self::cleanText((string)($body['default_place'] ?? ''), 120);
        $dashboardUrl = EmailService::baseUrl($config) . '/dashboard/';
        $subject = 'Federation link request from ' . ($name !== '' ? $name : $node);
        $message = "A Directory Server has requested a reciprocal federation link.\n\n" .
            "Directory Server: " . ($name !== '' ? $name : 'Unknown') . "\n" .
            "URL: " . $node . "\n" .
            ($description !== '' ? "Description: " . $description . "\n" : '') .
            ($defaultPlace !== '' ? "Default Place: " . $defaultPlace . "\n" : '') .
            "\nTo review this request, sign in to your Directory Server administration dashboard:\n" .
            $dashboardUrl . "\n\n" .
            "This notification does not create a referral or establish trust. Add the requesting Directory Server as a referral only if you wish to establish a reciprocal link.\n";

        $sent = 0;
        foreach ($admins as $admin) {
            if (EmailService::send($config, (string)$admin['email'], $subject, $message)) {
                $sent++;
            }
        }
        if ($sent === 0) {
            throw new RuntimeException('The notification could not be delivered to any administrator.');
        }

        $record = [
            'requestType' => self::REQUEST_TYPE,
            'requestingNode' => $node,
            'sourceIpHash' => $ipHash,
            'whenCreated' => gmdate('c', $now),
            'adminCount' => $sent,
        ];
        if ($existing) {
            $store->update('requests', (string)$existing['id'], $record);
        } else {
            $record['id'] = JsonStore::uuid();
            $store->insert('requests', $record);
        }

        return [
            'notified' => true,
            'admin_count' => $sent,
            'message' => 'Notification sent to ' . $sent . ' administrator(s).'
        ];
    }

    private static function cleanText(string $value, int $maxLength): string
    {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '');
        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
    }
}

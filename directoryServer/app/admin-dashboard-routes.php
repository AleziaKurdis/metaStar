<?php
use OvertePHP\AccountActivity;
use OvertePHP\Auth;
use OvertePHP\DomainService;
use OvertePHP\Http;
use OvertePHP\IceRegistrationService;
use OvertePHP\JsonStore;
use OvertePHP\PlaceService;
use OvertePHP\FederationService;
use OvertePHP\FederationNotificationService;

/** @var \OvertePHP\Router $router */

$requireDashboardAdmin = static function (Auth $auth): array {
    $account = $auth->currentAccount();
    if (!$account) Http::failure('Not logged in', 401);
    if (!DomainService::isAdmin($account)) Http::failure('Administrator access required', 403);
    return $account;
};

$router->add('GET', '/api/v1/admin/dashboard', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $accounts = $store->all('accounts');
    $domains = $store->all('domains');
    $places = $store->all('places');
    $tokens = $store->all('tokens');
    $requests = $store->all('requests');

    $onlineAccounts = 0;
    $verifiedAccounts = 0;
    foreach ($accounts as $account) {
        if (AccountActivity::isOnline($account, $config)) $onlineAccounts++;
        if (($account['accountEmailVerified'] ?? true) !== false) $verifiedAccounts++;
    }

    $activeDomains = 0;
    $reportedUsers = 0;
    foreach ($domains as $domain) {
        if (!empty($domain['active'])) $activeDomains++;
        $reportedUsers += max(0, (int)($domain['numUsers'] ?? 0));
    }

    $pendingRequests = 0;
    foreach ($requests as $request) {
        if (($request['status'] ?? 'pending') === 'pending') $pendingRequests++;
    }

    Http::success([
        'server' => [
            'name' => (string)($config['metaverse_name'] ?? 'Overte'),
            'version' => $config['server_version'] ?? null,
            'php_version' => PHP_VERSION,
            'server_time' => gmdate('c')
        ],
        'counts' => [
            'accounts' => count($accounts),
            'online_accounts' => $onlineAccounts,
            'verified_accounts' => $verifiedAccounts,
            'domains' => count($domains),
            'active_domains' => $activeDomains,
            'places' => count($places),
            'reported_users' => $reportedUsers,
            'tokens' => count($tokens),
            'pending_requests' => $pendingRequests
        ]
    ]);
});

$router->add('POST', '/api/v1/admin/federation/trigger', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);

    // The admin dashboard can keep federation timers running on servers
    // that have no registered domains. This deliberately does not update
    // domain heartbeat or activity records.
    // Keep the local Directory Server in the Federation List even when
    // this server has no registered domains sending heartbeats.
    FederationService::manageCurrentDirectory($store, $config);

    Http::success([
        'propagation' => FederationService::TimerLoopPropagation($store, $config),
    ]);
});

$router->add('GET', '/api/v1/admin/places', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $places = $store->all('places');
    usort($places, static fn(array $a, array $b): int => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = max(1, min(100, (int)($_GET['per_page'] ?? 50)));
    $total = count($places);
    $places = array_slice($places, ($page - 1) * $perPage, $perPage);
    $GLOBALS['overte_php_config'] = $config;
    $accountsById = [];
    foreach ($store->all('accounts') as $account) {
        $accountsById[(string)($account['id'] ?? '')] = (string)($account['username'] ?? '');
    }
    $placeInfo = array_map(static function (array $place) use ($store, $accountsById): array {
        $info = PlaceService::info($store, $place);
        $domain = PlaceService::domainFor($store, $place);
        $sponsorId = (string)($domain['sponsorAccountId'] ?? $place['sponsorAccountId'] ?? '');
        $info['user_name'] = $accountsById[$sponsorId] ?? '—';
        return $info;
    }, $places);
    Http::success([
        'places' => $placeInfo,
        'current_page' => $page,
        'per_page' => $perPage,
        'total_pages' => max(1, (int)ceil($total / $perPage)),
        'total_entries' => $total
    ]);
});


$router->add('GET', '/api/v1/admin/domains', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $domains = $store->all('domains');
    usort($domains, static fn(array $a, array $b): int => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    $page = max(0, (int)($_GET['page'] ?? 0));
    $perPage = max(1, min(100, (int)($_GET['per_page'] ?? 100)));
    $total = count($domains);
    $domains = array_slice($domains, $page * $perPage, $perPage);
    Http::success([
        'domains' => array_map(static fn(array $domain): array => DomainService::info($domain, $store, $config), $domains),
        'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]
    ]);
});


$router->add('GET', '/api/v1/federation', static function (array $params, JsonStore $store, Auth $auth, array $config): never {
    Http::json(FederationService::publicFederationList($store->all('federation')));
});

$router->add('GET', '/api/v1/admin/federation', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $entries = $store->all('federation');
    usort($entries, static fn(array $a, array $b): int => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
    Http::success(['federation' => $entries]);
});

$router->add('POST', '/api/v1/federation/propagation', static function (array $params, JsonStore $store, Auth $auth, array $config): never {
    $body = Http::body();
    $node = $body['node'] ?? null;

    // The node parameter is the caller's claimed Directory Server URL.
    // Trust it only if it is already known locally, through the Federation List
    // first, or through an explicitly trusted Referral.
    if (!is_string($node) || !FederationService::isTrustedPropagationNode($store, $node)) {
        Http::json([
            'status' => 'not_trusted',
            'message' => 'The requesting Directory Server is not currently present in this server Federation List or Referrals.',
        ]);
    }

    Http::success([
        'federation' => FederationService::propagationFederationList($store->all('federation')),
    ]);
});

$router->add('POST', '/api/v1/federation/referral-request', static function (array $params, JsonStore $store, Auth $auth, array $config): never {
    try {
        $result = FederationNotificationService::receive(
            $store,
            $config,
            Http::body(),
            (string)($_SERVER['REMOTE_ADDR'] ?? '')
        );
        Http::success($result);
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});

$router->add('GET', '/api/v1/federation/referral', static function (array $params, JsonStore $store, Auth $auth, array $config): never {
    Http::success([
        'referrals' => FederationService::publicReferralUrls($store->all('federation_referrals'))
    ]);
});

$router->add('GET', '/api/v1/admin/federation/referrals', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $referrals = [];
    foreach ($store->all('federation_referrals') as $referral) {
        $trustStatus = in_array(($referral['trustStatus'] ?? 'trusted'), ['trusted', 'non-reciprocal', 'distrusted'], true)
            ? (string)$referral['trustStatus']
            : 'trusted';
        try {
            // Trust is local policy; it must not hide the remote server's identity
            // or public metadata from the administrator.
            $metadata = FederationService::fetchMetaverseInfo((string)($referral['url'] ?? ''));
            $referrals[] = [
                'id' => (string)($referral['id'] ?? ''),
                'url' => (string)($referral['url'] ?? ''),
                'when_created' => (string)($referral['whenCreated'] ?? ''),
                'when_modified' => (string)($referral['whenModified'] ?? $referral['whenCreated'] ?? ''),
                'trust_status' => $trustStatus,
                'status' => $trustStatus === 'distrusted' ? 'distrusted' : 'online',
                'metaverse_name' => (string)($metadata['metaverse_name'] ?? ''),
                'metaverse_nick_name' => (string)($metadata['metaverse_nick_name'] ?? ''),
                'metaverse_description' => (string)($metadata['metaverse_description'] ?? ''),
                'default_place' => (string)($metadata['default_place'] ?? ''),
            ];
        } catch (\Throwable $error) {
            $referrals[] = [
                'id' => (string)($referral['id'] ?? ''),
                'url' => (string)($referral['url'] ?? ''),
                'when_created' => (string)($referral['whenCreated'] ?? ''),
                'when_modified' => (string)($referral['whenModified'] ?? $referral['whenCreated'] ?? ''),
                'trust_status' => $trustStatus,
                'status' => $trustStatus === 'distrusted' ? 'distrusted' : 'unavailable',
                'error' => $error->getMessage(),
            ];
        }
    }
    Http::success(['referrals' => $referrals]);
});

$router->add('POST', '/api/v1/admin/federation/referrals/check', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $currentNode = DomainService::metaverseBaseUrl($config);
    $results = [];
    foreach ($store->all('federation_referrals') as $referral) {
        $id = (string)($referral['id'] ?? '');
        $url = (string)($referral['url'] ?? '');
        $trustStatus = (string)($referral['trustStatus'] ?? 'trusted');
        if ($id === '' || $url === '' || $trustStatus === 'distrusted') {
            continue;
        }
        try {
            $reciprocal = FederationService::verifyReferralReciprocity($store, $url, $currentNode);
            $results[] = [
                'id' => $id,
                'trust_status' => $reciprocal ? 'trusted' : 'non-reciprocal',
                'status' => 'checked',
            ];
        } catch (\Throwable $error) {
            // A failed request is inconclusive. Preserve the last known trust status.
            $results[] = [
                'id' => $id,
                'trust_status' => $trustStatus,
                'status' => 'unavailable',
                'message' => $error->getMessage(),
            ];
        }
    }
    Http::success([
        'checked' => count(array_filter($results, static fn(array $item): bool => $item['status'] === 'checked')),
        'unavailable' => count(array_filter($results, static fn(array $item): bool => $item['status'] === 'unavailable')),
        'results' => $results,
    ]);
});

$router->add('POST', '/api/v1/admin/federation/referrals/{referralId}/check', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $referral = $store->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === (string)$params['referralId']);
    if ($referral === null) {
        Http::failure('Referral not found.', 404);
    }
    $trustStatus = (string)($referral['trustStatus'] ?? 'trusted');
    if ($trustStatus === 'distrusted') {
        Http::failure('Restore this referral before checking reciprocity.', 409);
    }
    try {
        $reciprocal = FederationService::verifyReferralReciprocity(
            $store,
            (string)($referral['url'] ?? ''),
            DomainService::metaverseBaseUrl($config)
        );
        Http::success([
            'checked' => true,
            'trust_status' => $reciprocal ? 'trusted' : 'non-reciprocal',
            'message' => $reciprocal
                ? 'Reciprocity confirmed. The remote Directory Server refers back to this server.'
                : 'The remote Directory Server does not currently refer back.',
        ]);
    } catch (\Throwable $error) {
        // Keep the last known status when the remote server cannot be reached.
        Http::success([
            'checked' => false,
            'trust_status' => $trustStatus,
            'message' => 'The reciprocity check was unavailable. The previous trust status was preserved: ' . $error->getMessage(),
        ]);
    }
});

$router->add('POST', '/api/v1/admin/federation/referrals', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $body = Http::body();
    try {
        $url = FederationService::normalizeReferralUrl((string)($body['url'] ?? ''));
        if (FederationService::isCurrentDirectoryServer($url, $config)) {
            Http::failure('You cannot refer this Directory Server to itself.', 400);
        }
        $existingReferral = $store->first('federation_referrals', static fn(array $item): bool => ($item['url'] ?? '') === $url);
        $isNewReferral = $existingReferral === null;
        if ($existingReferral !== null) {
            if (($existingReferral['trustStatus'] ?? 'trusted') === 'trusted') {
                Http::failure('This referral is already registered.', 409);
            }
            $record = $store->update('federation_referrals', (string)$existingReferral['id'], [
                // Re-authorize locally, but do not claim reciprocity until
                // the remote Referral API confirms the reciprocal link.
                'trustStatus' => 'non-reciprocal',
                'distrustedAt' => null,
                'whenModified' => gmdate('c'),
            ]) ?? $existingReferral;
        } else {
            FederationService::fetchMetaverseInfo($url);
            $record = $store->insert('federation_referrals', [
                'id' => JsonStore::uuid(),
                'url' => $url,
                'whenCreated' => gmdate('c'),
                'trustStatus' => 'non-reciprocal',
            ]);
        }

        // Refresh this Directory Server's own advertised metadata immediately.
        // A newly referred peer may fetch our Federation List before the next
        // propagation cycle; ensure our name, description and default place are current.
        FederationService::manageCurrentDirectory($store, $config);

        // Determine the real trust status immediately so the dashboard reflects
        // reciprocity as soon as the referral is added or retried.
        $reciprocityCheck = 'unavailable';
        try {
            $isReciprocal = FederationService::verifyReferralReciprocity(
                $store,
                $url,
                DomainService::metaverseBaseUrl($config)
            );
            $reciprocityCheck = $isReciprocal ? 'reciprocal' : 'non_reciprocal';
            $record = $store->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === (string)$record['id']) ?? $record;
        } catch (\Throwable $error) {
            // An unavailable endpoint is inconclusive. Keep the referral locally
            // enabled but visibly unconfirmed until a successful check occurs.
        }

        // Run the normal propagation timer immediately on the next heartbeat.
        $timerState = $store->first('federation_state', static fn(array $item): bool => ($item['id'] ?? '') === 'timers');
        if ($timerState === null) {
            $store->insert('federation_state', [
                'id' => 'timers',
                'processingTime' => 0,
                'referralCheckLastProcessingTime' => 0,
            ]);
        } else {
            $store->update('federation_state', 'timers', [
                'processingTime' => 0,
                'referralCheckLastProcessingTime' => 0,
            ]);
        }

        $notification = ['sent' => false, 'message' => 'Notification not sent because this referral already existed.'];
        if ($isNewReferral) {
            try {
                $notification = FederationNotificationService::notifyRemote($url, $config);
            } catch (\Throwable $notificationError) {
                $notification = ['sent' => false, 'message' => $notificationError->getMessage()];
            }
        }

        Http::success(['referral' => $record, 'reciprocity_check' => $reciprocityCheck, 'notification' => $notification]);
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});

$router->add('POST', '/api/v1/admin/federation/referrals/{referralId}/notify', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $referral = $store->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === (string)$params['referralId']);
    if ($referral === null) {
        Http::failure('Referral not found.', 404);
    }
    if (($referral['trustStatus'] ?? 'trusted') !== 'non-reciprocal') {
        Http::failure('Notifications can only be sent for non-reciprocal referrals.', 409);
    }
    try {
        Http::success([
            'notification' => FederationNotificationService::notifyRemote((string)($referral['url'] ?? ''), $config)
        ]);
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});

$router->add('DELETE', '/api/v1/admin/federation/referrals/{referralId}', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $referral = $store->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === (string)$params['referralId']);
    if ($referral === null) {
        Http::failure('Referral not found.', 404);
    }

    $referralUrl = (string)($referral['url'] ?? '');
    $updatedReferral = $store->update('federation_referrals', (string)$params['referralId'], [
        'trustStatus' => 'distrusted',
        'distrustedAt' => gmdate('c'),
        'whenModified' => gmdate('c'),
    ]);
    if ($updatedReferral === null) {
        Http::failure('Referral not found.', 404);
    }

    // Distrusting a referral also removes that Directory Server from our local
    // Federation List, if it is currently present.
    try {
        $removedNode = FederationService::normalizeReferralUrl($referralUrl);
        foreach ($store->all('federation') as $entry) {
            $node = (string)($entry['node'] ?? '');
            if ($node === '') {
                continue;
            }
            try {
                if (FederationService::normalizeReferralUrl($node) === $removedNode && !empty($entry['id'])) {
                    $store->delete('federation', (string)$entry['id']);
                }
            } catch (\Throwable $error) {
                continue;
            }
        }
    } catch (\Throwable $error) {
        // The distrust record is retained even if legacy data has an invalid URL.
    }

    // Make the distrust effective on the next dashboard-triggered propagation run.
    $timerState = $store->first('federation_state', static fn(array $item): bool => ($item['id'] ?? '') === 'timers');
    if ($timerState === null) {
        $store->insert('federation_state', [
            'id' => 'timers',
            'processingTime' => 0,
            'referralCheckLastProcessingTime' => 0,
        ]);
    } else {
        $store->update('federation_state', 'timers', [
            'processingTime' => 0,
            'referralCheckLastProcessingTime' => 0,
        ]);
    }

    Http::success(['distrusted' => true]);
});

$router->add('POST', '/api/v1/admin/federation/referrals/{referralId}/restore', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $referral = $store->first('federation_referrals', static fn(array $item): bool => ($item['id'] ?? '') === (string)$params['referralId']);
    if ($referral === null) {
        Http::failure('Referral not found.', 404);
    }
    $updated = $store->update('federation_referrals', (string)$params['referralId'], [
        // Restoring local authorization does not prove reciprocal trust.
        'trustStatus' => 'non-reciprocal',
        'distrustedAt' => null,
        'whenModified' => gmdate('c'),
    ]);
    if ($updated === null) {
        Http::failure('Referral not found.', 404);
    }

    $timerState = $store->first('federation_state', static fn(array $item): bool => ($item['id'] ?? '') === 'timers');
    // Check reciprocity on the next heartbeat for every restored referral.
    $nextReferralCheck = 0;
    if ($timerState === null) {
        $store->insert('federation_state', [
            'id' => 'timers',
            'processingTime' => 0,
            'referralCheckLastProcessingTime' => $nextReferralCheck,
        ]);
    } else {
        $store->update('federation_state', 'timers', [
            'processingTime' => 0,
            'referralCheckLastProcessingTime' => $nextReferralCheck,
        ]);
    }

    Http::success(['restored' => true, 'referral' => $updated]);
});

$router->add('GET', '/api/v1/admin/ice/status', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    try {
        $service = new IceRegistrationService($store, $config);
        Http::success($service->status());
    } catch (\Throwable $error) {
        Http::success([
            'configured' => false,
            'registered' => false,
            'message' => $error->getMessage()
        ]);
    }
});

$router->add('POST', '/api/v1/admin/ice/enroll', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $body = Http::body();
    try {
        $service = new IceRegistrationService($store, $config);
        $result = $service->enroll((string)($body['enrollment_secret'] ?? ''));
        Http::success($result);
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});

$router->add('POST', '/api/v1/admin/ice/recover', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    $body = Http::body();
    try {
        $service = new IceRegistrationService($store, $config);
        $result = $service->recover((string)($body['enrollment_secret'] ?? ''));
        Http::success($result);
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});

$router->add('POST', '/api/v1/admin/ice/sync', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    try {
        $service = new IceRegistrationService($store, $config);
        $result = $service->sync();
        Http::success($result);
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});


$router->add('POST', '/api/v1/admin/ice/disconnect', static function (array $params, JsonStore $store, Auth $auth, array $config) use ($requireDashboardAdmin): never {
    $requireDashboardAdmin($auth);
    try {
        $service = new IceRegistrationService($store, $config);
        Http::success($service->disconnect());
    } catch (\Throwable $error) {
        Http::failure($error->getMessage(), 400);
    }
});

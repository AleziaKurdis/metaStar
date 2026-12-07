# Federation lifecycle

This guide describes how Directory Server referrals become reciprocal federation links, how the federation graph is refreshed, and how administrators can withdraw or restore a referral. It follows the current PHP implementation in `FederationService.php` and `admin-dashboard-routes.php`.

## Three distinct concepts

Keep these concepts separate:

1. **Local referral authorization:** an administrator has configured another Directory Server as a referral on this server.
2. **Reciprocity status:** the remote server's published referral list does, or does not, include this server.
3. **Federation membership:** the server belongs to the connected component reachable from this server through reciprocal links.

A local referral alone does not establish a reciprocal link. An old Federation List entry does not override a locally distrusted referral or create a graph edge.

## How a reciprocal link is formed

Each Directory Server publishes its eligible referral URLs through `GET /api/v1/federation/referral`. The response is a success envelope containing `data.referrals`.

The endpoint excludes referrals marked `distrusted`, but continues to publish `non-reciprocal` referrals. This allows the other server to discover the relationship and restore reciprocity without requiring the referral to be deleted and recreated.

A reciprocal link exists when both servers publish each other's URLs:

- A has a local referral to B.
- B's published referral list includes A.
- A's published referral list includes B.

The graph treats the connection as undirected only when both directions are present.

```mermaid
flowchart LR
    A["Directory Server A"]
    B["Directory Server B"]
    C["Directory Server C"]
    A -->|"publishes B"| B
    B -->|"publishes A"| A
    B -->|"publishes C"| C
    C -->|"publishes B"| B
    A ---|"reciprocal link"| B
    B ---|"reciprocal link"| C
```

## Adding a referral

An administrator adds a referral through `POST /api/v1/admin/federation/referrals`, supplying the remote Directory Server URL.

The server:

1. Normalizes and validates the HTTPS URL and prevents referring to itself.
2. Retrieves the remote server's public metaverse information.
3. Creates a local referral with status `non-reciprocal`.
4. Refreshes this server's own Federation List metadata.
5. Attempts an immediate reciprocity check against the remote Referral endpoint.
6. Resets federation timer state so the next heartbeat can process federation.
7. Sends a referral notification to the remote server only when this is a genuinely new referral.

If the remote Referral endpoint is unavailable, the local referral remains authorized but unconfirmed. An unavailable check is not evidence that the remote server refused the relationship.

If the URL already exists as a non-trusted referral, adding it again re-authorizes the existing record as `non-reciprocal`; it does not create a duplicate. A referral already marked `trusted` is rejected as already registered.

### Notifications do not create links

The receiving endpoint is `POST /api/v1/federation/referral-request`. A notification informs the remote administrators that a referral was created. It does not automatically create a referral on the receiving server, establish reciprocity, or change trust status. An administrator on the remote server must independently add the sender.

For an existing `non-reciprocal` referral, an administrator can manually notify the remote administrators through `POST /api/v1/admin/federation/referrals/{referralId}/notify`. Manual notifications are limited to non-reciprocal referrals and do not change status.

## Trust statuses

The referral record's `trustStatus` describes local authorization and the latest successful reciprocity observation:

| Status | Meaning | Published by this server? |
|---|---|---|
| `trusted` | The remote server's latest successful Referral API response included this server. | Yes |
| `non-reciprocal` | The referral is locally authorized, but the latest successful remote response did not include this server, or reciprocity has not yet been confirmed. | Yes |
| `distrusted` | A local administrator explicitly withdrew authorization. | No |

A network or API failure is an observation failure, not a new trust status. The last known status is preserved. The admin referral list also reports remote availability separately: an unavailable remote server is not automatically distrusted.

## How reciprocity is checked

An immediate check occurs when a referral is added or re-authorized. Administrators can also check all eligible referrals with `POST /api/v1/admin/federation/referrals/check`, or one referral with `POST /api/v1/admin/federation/referrals/{referralId}/check`.

The automatic graph refresh fetches each known remote server's Referral API. After a successful response:

- If the remote list contains this server's normalized URL, the local referral becomes `trusted`.
- If it does not, the local referral becomes `non-reciprocal`.

A failed request leaves the previous status unchanged. Explicitly distrusted referrals are skipped by automatic checks; an administrator must restore them first.

## Federation graph and membership

The graph refresh builds its view from this server's locally configured referrals (excluding distrusted ones), previously stored remote referral snapshots, and known Federation List nodes and URLs discovered in those snapshots.

It explores discovered referral URLs recursively, with a limit of 500 remote nodes processed in one run. The current server is the starting node. An edge is traversable only when each endpoint's snapshot lists the other endpoint.

The local Federation List is rebuilt from the connected component reachable from the current server. Therefore:

- A one-way referral is not enough to add a server to the connected federation.
- Removing one reciprocal edge does not remove a server if another reciprocal path still connects it.
- A disconnected server is removed even if an old Federation List snapshot still mentions it.
- An incoming Federation List response cannot independently establish membership.

```mermaid
flowchart TD
    Start["Start at this Directory Server"]
    Check["Follow a published referral"]
    Reverse{"Does the other server also publish this server?"}
    Add["Include reciprocal neighbor"]
    Explore["Explore that neighbor's referrals"]
    Skip["Do not traverse this one-way link"]
    Done["Rebuild local Federation List from reachable nodes"]
    Start --> Check --> Reverse
    Reverse -->|"Yes"| Add --> Explore
    Reverse -->|"No"| Skip
    Explore --> Check
    Add --> Done
    Skip --> Done
```

## Refresh and propagation timing

Federation processing is entered from the Directory Server heartbeat path through `FederationService::propagationProcess()`.

In production:

- The referral graph refresh is rate-limited to once every **10 minutes**.
- Metadata propagation to known reachable peers is rate-limited to once every **6 hours per peer**.
- A successfully fetched remote referral snapshot is retained for up to **30 days** if later requests fail.

Shorter intervals and shorter snapshot expiration are configurable only when debug mode is enabled. The settings are `federation_propagation_interval_seconds`, `federation_peer_interval_seconds`, and `federation_link_expiration_seconds`.

Timer state is stored in the `federation_state` collection under the `timers` record. `processingTime` controls the global graph-refresh interval. The current implementation also stores `referralCheckLastProcessingTime`, which is updated with the processing timestamp.

### What happens during an outage

When a remote Referral API request fails, the last successful snapshot is retained and the failed attempt time is updated. Cached links remain usable until the snapshot expiration period elapses. Once expired, cached links are cleared and no longer create reciprocal graph edges. A later successful fetch can restore the links if reciprocity is present again.

This grace period prevents a temporary outage from immediately breaking an otherwise healthy federation. It is not indefinite: a server that remains unreachable beyond the snapshot expiration is no longer connected through that cached relationship.

## Federation metadata propagation

The public Federation List endpoint is `GET /api/v1/federation`. It is intended for Places clients and returns the public list directly, without the usual success envelope.

The propagation endpoint is `POST /api/v1/federation/propagation`. A peer sends its own Directory Server URL in the `node` field. The receiver accepts the request only when that URL is already recognized in its local Federation List or referral records and is not explicitly blocked by local distrust. An accepted request returns a success envelope containing `data.federation`; an unrecognized caller receives `status: "not_trusted"`.

This check is based on the claimed node URL and local membership/authorization records. It is **not cryptographic authentication of the HTTP caller**.

Propagation exchanges metadata such as name, description, default place, and `whenModified`. It does not determine graph membership. Incoming metadata is accepted only for nodes already reachable through the reciprocal graph; the newer `whenModified` value is used when updating an existing record.

## Distrusting a referral

An administrator can distrust a referral through `DELETE /api/v1/admin/federation/referrals/{referralId}`. Despite the HTTP method, this operation does not delete the referral record. It:

1. Changes its status to `distrusted`.
2. Records `distrustedAt` and updates `whenModified`.
3. Removes the matching node from the local Federation List, if present.
4. Resets federation timer state so the next heartbeat can process the change.

A distrusted referral is excluded from the public Referral API and blocked from being reintroduced into the local Federation List by stale metadata or propagation responses.

Distrusted records are retained. The current implementation does not apply automatic time-based cleanup to them.

## Restoring a distrusted referral

An administrator can restore the existing record through `POST /api/v1/admin/federation/referrals/{referralId}/restore`.

Restoration clears `distrustedAt`, changes the status to `non-reciprocal`, and resets federation timers so the next heartbeat can check reciprocity. It re-authorizes the referral locally; it does not assume the remote server still refers back. The URL is published again, allowing the remote server to discover it. A successful reciprocity check is required before its status becomes `trusted` and it can contribute a graph edge.

The same re-authorization behavior is used when an administrator submits an existing non-trusted referral again through the add-referral endpoint.

## Data files and state

The JSON store collections relevant to federation are:

| Collection | Purpose |
|---|---|
| `federation` | Current Federation List, including public metadata and local processing metadata |
| `federation_referrals` | Locally configured referrals and their trust status |
| `federation_link_state` | Last successful remote referral snapshots and fetch/expiry timestamps |
| `federation_state` | Federation timer state |

Referral records and remote snapshots serve different purposes. Do not treat a missing remote snapshot as an explicit distrust decision, and do not edit or delete timer or snapshot records as a routine way to remove a referral. Use the administrator referral actions so local authorization remains consistent.

## Related documentation

- [Federation API routes](api-reference.md#directory-server--administration-and-federation)
- [Federation API examples](api-usage-examples.md#4-read-federation-information)
- [Architecture overview](architecture.md#federation)

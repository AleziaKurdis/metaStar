# API reference

This is an implementation-oriented route inventory for the current metaStar source tree. It is not a claim that every route has been validated against every Overte client version. The Directory Server aims to preserve the relevant Iamus/Overte API contracts; metaStar-specific administration, federation, and ICE integration routes are identified separately.

For installation procedures, see [Install the Directory Server](install-directory-server.md) and [Install the ICE Server](install-ice-server.md). For copyable request examples, see [API usage examples](api-usage-examples.md). For the referral and trust lifecycle behind the federation routes, see [Federation lifecycle and trust model](federation-lifecycle.md).

## Which service owns which API?

| API | Service | Transport | Purpose |
|---|---|---|---|
| Directory / Metaverse API | PHP Directory Server | HTTP(S) | Accounts, domains, places, presence, social relationships, metaverse metadata |
| Federation API | PHP Directory Server | HTTP(S) | Directory Server referrals, propagation, and federation administration |
| ICE data protocol | Go ICE Server | UDP | Overte ICE rendezvous and peer coordination |
| ICE control API | Go ICE Server | HTTPS | Directory enrollment, domain ownership synchronization, and diagnostics |

The ICE data protocol and ICE control API are separate interfaces. The Directory Server's public ICE discovery endpoint returns the address advertised to Overte; it does not expose enrollment credentials.

## Authentication conventions

- **Public** means the route does not require a logged-in account in the route handler.
- **Account** means an authenticated account/token is required. The accepted scope and ownership rules are endpoint-specific.
- **Admin** means the route checks the administrator role through the dashboard authorization helper.
- **Domain credential** means the endpoint applies domain API-key or domain-token authorization, sometimes with sponsor/admin alternatives.
- **Conditional** means authentication depends on configuration or the specific operation.

The OAuth token endpoint issues account tokens. Do not assume that an account token, a domain API key, an ICE bootstrap secret, and an ICE registration token are interchangeable.

## Directory Server — core and compatibility routes

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/metaverse_info` | Public | Metaverse metadata compatibility endpoint |
| GET | `/api/v1/metaverse_info` | Public | Versioned metaverse metadata |
| GET | `/api/v1/ice-server` | Public | Public ICE hostname and UDP protocol port |
| POST | `/oauth/token` | Credentials / refresh token | Issue or refresh an account token |
| GET | `/api/v1/users` | Account; admin expansion conditional | Search/list users, including supported relationship and online filters |
| POST | `/api/v1/users` | Account creation rules | Create an account |
| GET | `/api/v1/account/{accountId}` | Account / owner rules | Read account information |
| POST | `/api/v1/account/{accountId}` | Account / owner rules | Update account information |
| DELETE | `/api/v1/account/{accountId}` | Account / owner rules | Delete an account |
| GET | `/api/v1/account/{accountId}/field/{fieldname}` | Account / owner rules | Read an account field |
| POST | `/api/v1/account/{accountId}/field/{fieldname}` | Account / owner rules | Update an account field |
| POST | `/api/v1/token/new` | Account | Create an additional account token |
| GET | `/api/v1/account/{accountId}/tokens` | Account / owner rules | List account tokens |
| DELETE | `/api/v1/account/{accountId}/tokens` | Account / owner rules | Revoke account tokens |
| DELETE | `/api/v1/account/{accountId}/tokens/{tokenId}` | Account / owner rules | Revoke one token |
| GET | `/api/v1/tokens` | Admin / scoped access | List tokens |
| GET | `/api/v1/accounts` | Admin / scoped access | List accounts |
| GET | `/api/v1/setup/status` | Public | Check whether initial administrator setup is required |
| POST | `/api/v1/setup/admin` | Initial setup conditions | Create the initial administrator |

Account verification and password-reset routes:

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/account/verify/email` | Verification link | Verify an email address and redirect |
| POST | `/api/v1/account/verify/email/resend` | Public, response deliberately non-enumerating | Request another verification email |
| POST | `/api/v1/account/password/reset/request` | Public, response deliberately non-enumerating | Request a password-reset email |
| POST | `/api/v1/account/password/reset` | Reset token | Set a new password |

## Directory Server — domains and places

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/domains` | Account | List domains sponsored by the authenticated account |
| POST | `/api/v1/domains` | Account | Create a domain and its initial place |
| GET | `/api/v1/domains/{domainId}` | Public compatibility behavior | Read domain information |
| GET | `/api/v1/domains/{domainId}/field/{fieldname}` | Public/field-specific | Read a domain field |
| POST | `/api/v1/domains/{domainId}/field/{fieldname}` | Domain credential / ownership rules | Update a domain field |
| PUT | `/api/v1/domains/{domainId}` | Domain API key, domain token, sponsor, or admin depending on fields | Update domain information and heartbeat data |
| DELETE | `/api/v1/domains/{domainId}` | Ownership/admin rules | Delete a domain |
| GET | `/api/v1/domains/{domainId}/public_key` | Public | Read a domain public key |
| PUT | `/api/v1/domains/{domainId}/public_key` | Domain credential / admin rules | Update a domain public key |
| PUT | `/api/v1/domains/{domainId}/ice_server_address` | Domain credential / admin rules | Set the domain ICE server address |
| POST | `/api/v1/domains/temporary` | Configuration-dependent | Create a temporary domain when enabled |
| GET | `/api/v1/places` | Public | List/search places |
| POST | `/api/v1/places/current` | Place token | Publish current place state |
| POST | `/api/v1/places/current/refreshkey` | Place token | Refresh the current place API key |
| GET | `/api/v1/user/domains` | Account | List the current account's domains |
| GET | `/api/v1/user/places` | Account | List the current account's places |
| POST | `/api/v1/user/places` | Account | Create a place |
| GET | `/api/v1/places/{placeId}` | Public | Read place information |
| GET | `/api/v1/user/places/{placeId}` | Account / manager rules | Read an owned or managed place |
| PUT | `/api/v1/places/{placeId}` | Owner/manager/admin rules | Update place information |
| DELETE | `/api/v1/places/{placeId}` | Owner/manager/admin rules | Delete a place |
| DELETE | `/api/v1/user/places/{placeId}` | Owner/manager rules | Delete a place through the user route |
| GET | `/api/v1/places/{placeId}/field/{fieldname}` | Public/field-specific | Read a place field |
| POST | `/api/v1/places/{placeId}/field/{fieldname}` | Owner/manager rules | Update a place field |

## Directory Server — activity, social, and profile routes

| Method | Path | Access | Purpose |
|---|---|---|---|
| PUT | `/api/v1/user/location` | Account | Update the current user's location |
| PUT | `/api/v1/user/heartbeat` | Account | Update heartbeat/location state and return session ID when available |
| GET | `/api/v1/users/{accountId}/location` | Owner, admin, friend, or connection | Read permitted user location |
| GET | `/api/v1/user/friends` | Account | List friends |
| POST | `/api/v1/user/friends` | Account | Add a friend |
| DELETE | `/api/v1/user/friends/{param1}` | Account | Remove a friend |
| GET | `/api/v1/user/connections` | Account | List connections |
| GET | `/api/v1/users/connections` | Account | List connection details for the current user |
| POST | `/api/v1/user/connections` | Account | Explicitly rejected; connections cannot be added this way |
| DELETE | `/api/v1/user/connections/{param1}` | Account | Remove a connection |
| POST | `/api/v1/user/connection_request` | Account | Handle a connection request |
| DELETE | `/api/v1/user/connection_request` | Account | Cancel pending connection requests |
| GET | `/api/v1/user/locker` | Account | Read the user's locker |
| POST | `/api/v1/user/locker` | Account | Replace locker data |
| PUT | `/api/v1/user/public_key` | Account | Upload the user's session public key |
| GET | `/api/v1/users/{accountId}/public_key` | Public | Read a user's simplified public-key information |
| GET | `/api/v1/profile/{accountId}` | Public/profile visibility rules | Read one public profile |
| GET | `/api/v1/profiles` | Public/profile visibility rules | List visible profiles |
| GET | `/api/v1/user/profile` | Account | Read the current user's profile |
| GET | `/api/v1/user/relationship-requests` | Account | List relationship requests |
| POST | `/api/v1/user/relationship-requests` | Account | Create a relationship request |
| POST | `/api/v1/user/relationship-requests/{requestId}/accept` | Recipient account | Accept a relationship request |
| POST | `/api/v1/user/relationship-requests/{requestId}/reject` | Recipient account | Reject a relationship request |
| DELETE | `/api/v1/user/relationship-requests/{requestId}` | Request owner | Cancel a relationship request |

## Directory Server — administration and federation

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/dashboard` | Admin | Dashboard summary |
| POST | `/api/v1/admin/federation/trigger` | Admin | Trigger federation processing |
| GET | `/api/v1/admin/places` | Admin | List places for administration |
| GET | `/api/v1/admin/domains` | Admin | List domains for administration |
| GET | `/api/v1/federation` | Public | Return the public Federation List |
| GET | `/api/v1/admin/federation` | Admin | Read the local Federation List |
| POST | `/api/v1/federation/propagation` | Public route with trust validation | Return propagation metadata only to an accepted node |
| POST | `/api/v1/federation/referral-request` | Public, rate-limited | Receive a referral notification request |
| GET | `/api/v1/federation/referral` | Public | Publish referral URLs eligible for propagation |
| GET | `/api/v1/admin/federation/referrals` | Admin | List referrals with remote metadata and local trust status |
| POST | `/api/v1/admin/federation/referrals/check` | Admin | Check reciprocity for eligible referrals |
| POST | `/api/v1/admin/federation/referrals/{referralId}/check` | Admin | Check one referral's reciprocity |
| POST | `/api/v1/admin/federation/referrals` | Admin | Add or re-authorize a referral |
| POST | `/api/v1/admin/federation/referrals/{referralId}/notify` | Admin | Manually notify remote administrators for a non-reciprocal referral |
| DELETE | `/api/v1/admin/federation/referrals/{referralId}` | Admin | Mark a referral distrusted and remove its matching local federation entry |
| POST | `/api/v1/admin/federation/referrals/{referralId}/restore` | Admin | Restore local authorization; reciprocity remains unconfirmed until checked |

Federation is a graph of Directory Servers and reciprocal referrals. A referral being present locally does not by itself prove reciprocity. A remote request failure is inconclusive and must not be interpreted as proof that the remote server distrusts this server. See [architecture](architecture.md) for the high-level model and [Federation lifecycle and trust model](federation-lifecycle.md) for detailed behavior.

## Directory Server — ICE administration

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/admin/ice/status` | Admin | Read local ICE registration status |
| POST | `/api/v1/admin/ice/enroll` | Admin | Perform the configured enrollment operation |
| POST | `/api/v1/admin/ice/recover` | Admin | Recover the Directory Server's ICE registration |
| POST | `/api/v1/admin/ice/sync` | Admin | Request immediate domain synchronization |
| POST | `/api/v1/admin/ice/disconnect` | Admin | Disconnect/unregister from the ICE service |

The Directory Server also has CLI operations. See [ICE registration and operations](ice-registration.md). HTTP heartbeat and domain lifecycle requests queue synchronization work; the scheduler worker performs outbound HTTPS calls.

## ICE Server — HTTPS control API

The Go ICE service exposes its own control API. The routes below are registered by the current Go server. The health endpoint is public; enrollment/recovery use the bootstrap secret, and registration, unregister, and peer inspection use the directory-specific registration token:

| Method | Path | Authentication | Purpose |
|---|---|---|---|
| POST | `/v1/enroll` | Shared bootstrap secret | First-time Directory Service enrollment; returns a directory-specific registration token |
| POST | `/v1/register` | Directory registration token | Replace the complete domain UUID ownership list |
| POST | `/v1/unregister` | Directory registration token | Revoke registration and release the directory's domain UUID ownership |
| GET | `/health` | Public | Basic HTTPS service health check |
| POST | `/v1/enroll` | Shared bootstrap secret | First-time Directory Service enrollment; returns a directory-specific registration token |
| POST | `/v1/recover` | Shared bootstrap secret | Recover/rotate a Directory Service registration token |
| POST | `/v1/register` | Directory registration token | Replace the complete domain UUID ownership list |
| PUT | `/v1/register` | Directory registration token | Compatibility method for complete domain UUID ownership synchronization |
| POST | `/v1/unregister` | Directory registration token | Revoke registration and release the directory's domain UUID ownership |
| GET | `/v1/peers?directory_id={directoryId}` | Directory registration token | List only the requesting directory's currently admitted active peers |

The UDP ICE data protocol is not an HTTP API. Its current implementation covers a limited unfragmented/unobfuscated packet subset. It does not implement the full reliable UDT transport and is not yet validated end-to-end against unmodified Overte binaries. See the [ICE Server README](../iceServer/README.md) and [interoperability test procedure](../iceServer/docs/overte-interoperability.md).

## Request and response details

This inventory intentionally summarizes route purposes rather than duplicating every request schema. For exact request fields, validation, status codes, and response envelopes, consult the corresponding route handler and service implementation. For common copyable workflows, see [API usage examples](api-usage-examples.md). The next documentation increment should expand the highest-use compatibility endpoints with verified JSON examples and error cases.

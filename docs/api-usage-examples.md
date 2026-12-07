# API usage examples

This guide provides copyable examples for common Directory Server and ICE control workflows. The examples are based on the current PHP route handlers, service code, and ICE operator documentation. They are not a substitute for the complete Overte/Iamus protocol specification.

Replace every `DIRECTORY_URL`, identifier, and credential placeholder before running a command. Use HTTPS. Do not paste real passwords, API keys, access tokens, enrollment secrets, or registration tokens into public logs or issue reports.

## Common conventions

The PHP Directory Server accepts JSON request bodies on the routes shown below. A successful response commonly uses this envelope:

```json
{
  "status": "success",
  "data": {}
}
```

Some compatibility routes return additional top-level fields as well. Error responses are machine-readable and commonly contain `status: "failure"` and an `error` string. Exact status codes and messages depend on the route and validation failure.

For account-authenticated requests, send:

```http
Authorization: Bearer ACCOUNT_ACCESS_TOKEN
Content-Type: application/json
Accept: application/json
```

The server retains a legacy raw-token Authorization format and, by default, a legacy `access_token` query parameter. Prefer the Bearer header. Operators can disable query-string access tokens with `allow_query_access_tokens: false`.

## 1. Authenticate an account

### Request a new account token

The OAuth password grant accepts `username` (username or email), `password`, and an optional scope. Supported scopes are `owner`, `domain`, and `place`.

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://DIRECTORY_URL/oauth/token" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  --data '{
    "grant_type": "password",
    "username": "YOUR_USERNAME",
    "password": "YOUR_PASSWORD",
    "scope": "owner"
  }'
```

A successful response has this shape (values are illustrative):

```json
{
  "access_token": "ACCESS_TOKEN",
  "token_type": "Bearer",
  "expires_in": 604800,
  "refresh_token": "REFRESH_TOKEN",
  "scope": "owner",
  "created_at": 2000000000,
  "account_id": "ACCOUNT_UUID",
  "account_name": "YOUR_USERNAME",
  "account_roles": ["user"]
}
```

Use the returned `access_token` in the Authorization header. Keep both tokens private. The example's expiry value is illustrative; the server calculates it from its configured token lifetime.

### Refresh an account token

A refresh request supplies the refresh token and must also be authenticated as the same account that owns it:

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://DIRECTORY_URL/oauth/token" \
  -H "Authorization: Bearer CURRENT_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  --data '{
    "grant_type": "refresh_token",
    "refresh_token": "REFRESH_TOKEN"
  }'
```

The response uses the same token fields as the password grant. The previous token is not immediately revoked when the replacement is issued.

## 2. Create and update a domain

### Create a domain

Creating a domain requires an authenticated account. The request body contains a `domain` object with a `label`. The server creates an initial Place automatically and returns both records.

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://DIRECTORY_URL/api/v1/domains" \
  -H "Authorization: Bearer OWNER_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  --data '{
    "domain": {
      "label": "MyDomain",
      "network_address": "203.0.113.20",
      "network_port": 40102
    }
  }'
```

The response includes `data.domain` and `data.place`. The created domain's `api_key` is returned as `data.domain.api_key`; the linked Place includes its `current_api_key`. Save these credentials securely when the response is received. Do not assume they can be retrieved later in plaintext.

The domain label must start with a letter and may contain letters, digits, `+`, `-`, `_`, and `.`; the configured maximum length applies. A duplicate domain name is rejected. The network port, when supplied, must be numeric and between 1 and 65535.

### Read a domain

```sh
curl --fail-with-body --silent --show-error \
  "https://DIRECTORY_URL/api/v1/domains/DOMAIN_UUID" \
  -H "Accept: application/json"
```

The route is publicly readable and returns the domain under both `data.domain` and the compatibility top-level `domain` property.

### Update domain metadata or heartbeat data

The compatibility update route accepts a `domain` object. A domain API key can authorize a write by supplying `api_key` in that object. Domain-scope account tokens, the sponsor, or an administrator can authorize other supported operations according to the field-level rules.

For example, a Domain Server can publish heartbeat counters:

```sh
curl --fail-with-body --silent --show-error \
  -X PUT "https://DIRECTORY_URL/api/v1/domains/DOMAIN_UUID" \
  -H "Content-Type: application/json" \
  --data '{
    "domain": {
      "api_key": "DOMAIN_API_KEY",
      "heartbeat": {
        "num_users": 3,
        "anon_users": 1
      }
    }
  }'
```

The handler updates the heartbeat timestamp and marks the domain active. It queues ICE reconciliation work locally; the HTTP request does not wait for an outbound ICE control call.

Do not include a domain API key in a URL or a public example. The example above uses a placeholder only.

## 3. Create a Place and publish its current activity

### Create an additional Place

An authenticated account can create a Place on a domain it sponsors (or as an administrator). The domain must exist and have a network address. The request accepts a `place` object; `name`, `description`, `address`, and `domainId` are required.

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://DIRECTORY_URL/api/v1/user/places" \
  -H "Authorization: Bearer OWNER_ACCESS_TOKEN" \
  -H "Content-Type: application/json" \
  --data '{
    "place": {
      "name": "MyWorkshop",
      "description": "A place to build and explore.",
      "domainId": "DOMAIN_UUID",
      "address": "/0,0,0/0,0,0,1",
      "maturity": "everyone",
      "tags": ["building", "community"],
      "thumbnail": "https://example.org/images/workshop.jpg",
      "images": []
    }
  }'
```

The response contains `data.place` and `data.maturity-categories`. The Place's `current_api_key` is returned at creation. Store it securely: the current-activity endpoint uses this key rather than the account Bearer token.

Place names follow the same leading-letter and allowed-character pattern as domain names. Descriptions are limited to 1024 characters. The address must use the position/orientation form, such as `/x,y,z/x,y,z,w`; signed decimal components are accepted. Thumbnail and image values, when supplied, must be HTTP(S) URLs.

### Publish current attendance and information

The current-activity endpoint authenticates with `placeId` and `current_api_key` in the JSON body:

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://DIRECTORY_URL/api/v1/places/current" \
  -H "Content-Type: application/json" \
  --data '{
    "placeId": "PLACE_UUID",
    "current_api_key": "PLACE_CURRENT_API_KEY",
    "current_attendance": 4,
    "current_images": [
      "https://example.org/images/workshop-view.jpg"
    ],
    "current_info": "A building session is in progress."
  }'
```

The activity fields are optional, but when supplied attendance must be a non-negative number, `current_images` must be an array of strings, and `current_info` must be a string. Every accepted update refreshes the Place activity timestamp. The endpoint returns a success envelope.

## 4. Read federation information

Federation has two public read endpoints with different purposes.

### Public Federation List

```sh
curl --fail-with-body --silent --show-error \
  "https://DIRECTORY_URL/api/v1/federation" \
  -H "Accept: application/json"
```

This endpoint returns the public Federation List directly (not inside the usual `data` envelope). It is intended for Places clients.

### Public referral list

```sh
curl --fail-with-body --silent --show-error \
  "https://DIRECTORY_URL/api/v1/federation/referral" \
  -H "Accept: application/json"
```

The response is a success envelope containing `data.referrals`, an array of referral URLs. Referrals marked locally as distrusted are excluded. Non-reciprocal referrals remain published so the other Directory Server can discover the relationship and restore reciprocity.

### Request propagation metadata

A known Directory Server can request the current propagation list by identifying itself in the JSON body:

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://DIRECTORY_URL/api/v1/federation/propagation" \
  -H "Content-Type: application/json" \
  --data '{
    "node": "https://CALLING-DIRECTORY.example.org"
  }'
```

If the supplied node is recognized in the receiving server's Federation List or referral records, the response is a success envelope containing `data.federation`. Otherwise the route returns `status: "not_trusted"` and a message explaining that the caller is not currently recognized. This endpoint does not use an account Bearer token; trust is checked against the node URL.

A propagation response is not an invitation to add arbitrary servers. Federation membership still depends on the reciprocal-referral graph and local trust policy. See [architecture](architecture.md#federation).

## 5. Enroll and synchronize with the ICE Server

The ICE HTTPS control API is a separate service from the PHP Directory Server API. These examples describe the current development control protocol. The Go ICE service is not yet validated end-to-end against unmodified Overte Domain Servers and clients; do not interpret successful control-plane enrollment as proof of Overte ICE interoperability.

### First-time enrollment

The ICE host's HTTPS certificate must be trusted and hostname verification must remain enabled. Enrollment uses the shared bootstrap secret and sends the Directory Server's stable ID, public base URL, and complete current domain UUID list.

```sh
curl --fail-with-body --silent --show-error \
  -X POST "https://ICE_SERVER_HOST/v1/enroll" \
  --cacert /path/to/ice-server.crt \
  -H "Authorization: Bearer ICE_ENROLLMENT_SECRET" \
  -H "Content-Type: application/json" \
  --data '{
    "directory_id": "my-directory",
    "base_url": "https://DIRECTORY_URL",
    "domains": [
      "DOMAIN_UUID"
    ]
  }'
```

The successful response contains a directory-specific `registration_token`. Keep it private. The PHP integration stores it in the private `data/ice-registration.json` file; the recommended operator flow is to run the CLI rather than manually handling the token.

### Recommended PHP CLI workflow

From the deployed `directoryServer/` directory:

```sh
export OVERTE_ICE_ENROLLMENT_SECRET='YOUR_BOOTSTRAP_SECRET'
php bin/ice-sync.php enroll
unset OVERTE_ICE_ENROLLMENT_SECRET
```

The enrollment command refuses to enroll again when a local registration file already exists. Use `sync` for routine reconciliation:

```sh
php bin/ice-sync.php sync
```

If the local registration token was lost, use the recovery command with the bootstrap secret:

```sh
export OVERTE_ICE_ENROLLMENT_SECRET='YOUR_BOOTSTRAP_SECRET'
php bin/ice-sync.php recover
unset OVERTE_ICE_ENROLLMENT_SECRET
```

Configure `ice_control_url`, `ice_control_ca_file`, and a stable `ice_directory_id` in the private local configuration. The control URL must be HTTPS; the CA/certificate file must be readable. The public Directory Server URL must also be configured as HTTPS.

After enrollment, run `php bin/scheduler.php` from cron (normally every minute). Domain creation/deletion and periodic heartbeat activity queue reconciliation locally; the scheduler worker performs outbound HTTPS requests and retries failed work. See [ICE registration and operations](ice-registration.md) for deployment details.

### Inspect active peers

The ICE control API can return only the active peers belonging to the requesting Directory Server:

```sh
curl --fail-with-body --silent --show-error \
  "https://ICE_SERVER_HOST/v1/peers?directory_id=my-directory" \
  --cacert /path/to/ice-server.crt \
  -H "Authorization: Bearer DIRECTORY_REGISTRATION_TOKEN"
```

An empty active-peer list means no peers for that directory have a currently verified heartbeat within the service's active window. It does not mean the persistent domain ownership registry is empty.

## Related documentation

- [API route inventory](api-reference.md)
- [Architecture and federation model](architecture.md)
- [Directory Server ↔ ICE registration and operations](ice-registration.md)
- [ICE enrollment protocol](../iceServer/docs/enrollment.md)
- [ICE interoperability test procedure](../iceServer/docs/overte-interoperability.md)

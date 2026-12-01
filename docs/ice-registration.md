# Directory Server ↔ metaStar ICE registration

The Directory Server synchronizes its complete domain UUID list with the Go ICE control API. Domain creation and deletion enqueue immediate reconciliation; domain heartbeats enqueue periodic synchronization when due. A separate CLI worker performs network requests, keeping ICE calls out of HTTP responses and allowing temporary ICE outages to be retried without blocking Domain Server API requests.

## Configuration

Add these values to `config/local.php`:

```php
'metaverse_server_url' => 'https://directory.example.org',
'default_ice_server_url' => 'https://ice.example.org',
'default_ice_server_port' => 7337,
'ice_control_url' => 'https://ice.example.org',
'ice_control_ca_file' => dirname(__DIR__) . '/certificates/ice-server.crt',
'ice_directory_id' => 'my-overte-directory',
```

- `metaverse_server_url` is the public HTTPS base URL of this Directory Server. The ICE service uses it to fetch domain public keys.
- `ice_control_url` is the ICE HTTPS control API origin on standard TCP 443. It is **not** the same as `default_ice_server_url`, which is the address advertised to Overte clients and Domain Servers. It may use a DNS hostname with a CA-issued certificate, independently of the public IPv4 address advertised for UDP.
- `ice_control_ca_file` must be a readable PEM CA/certificate file that trusts the ICE HTTPS certificate. The example configuration points to `directoryServer/certificates/ice-server.crt`. Create this folder if it is missing, then upload the ICE server's public certificate there using FTP. The folder is outside `public/`, so it is not web-accessible when the project is deployed as documented. Do not copy the ICE server's private key. TLS peer and hostname verification remain enabled; never disable verification to work around trust errors.
- `ice_directory_id` is a stable unique identifier. Do not change it after enrollment.
- Keep `config/local.php`, any private CA file, and the `data/ice-registration.json` token file private. The token file is created with mode 0600.

Forward TCP 443 and UDP 7337 from the router to the ICE host. TCP 443 is the HTTPS control API; UDP 7337 is the Overte ICE protocol. The ICE service binds both ports directly; no reverse proxy is needed.

For certificate installation and renewal, see the [ICE TLS certificate guide](../iceServer/docs/tls-certificates.md).

## Public ICE address discovery

The Directory Server exposes the public ICE address for Domain Server discovery:

```http
GET /api/v1/ice-server
```

The endpoint is public and does not require an access token. It returns the ICE hostname and UDP protocol port separately. The port is controlled by `default_ice_server_port` (default `7337`) and is independent of any port in the HTTPS URL:

```json
{
  "status": "success",
  "data": {
    "ice_server": {
      "hostname": "ice.example.org",
      "port": 7337
    }
  }
}
```

The hostname comes from `default_ice_server_url`. If that setting is empty, the Directory Server preserves the existing metaverse-info fallback to `metaverse_server_url`, then to the request host when no public base URL is configured. The endpoint rejects a missing or invalid HTTP(S) URL, or an invalid protocol port, with HTTP 503. The legacy metaverse-info response remains unchanged.

This is the public ICE address used by Overte Domain Servers and clients. It is **not** `ice_control_url`, which is the separate HTTPS control API used by the Directory Server to enroll and synchronize domains. Never expose the ICE enrollment secret or per-directory registration token through this endpoint.

The existing `/server` compatibility prefix is also supported, so deployments using the Domain Server's conventional URL layout can request `/server/api/v1/ice-server`.


## First-time enrollment

Set the bootstrap secret only in the shell environment and enroll once:

```sh
export OVERTE_ICE_ENROLLMENT_SECRET='THE_SECRET_PRINTED_DURING_ICE_INSTALL'
php bin/ice-sync.php enroll
unset OVERTE_ICE_ENROLLMENT_SECRET
```

The command sends the complete current domain list to `POST /v1/enroll`, then saves the returned per-directory registration token in `data/ice-registration.json`. It refuses to enroll again when that file already exists. Do not put the bootstrap secret in a command-line argument, source file, or Git commit.

An empty domain list is valid during initial enrollment. A later sync publishes the full list.

## Synchronization

Run:

```sh
php bin/ice-sync.php sync
```

The command sends the complete current domain UUID list to `POST /v1/register`. Removed domains are removed from this Directory Service's ICE ownership list; the ICE service evicts peers whose ownership changed.

For low-maintenance hosting, configure the scheduler worker to run every minute (adjust the PHP path and project path for the host):

```cron
* * * * * /usr/bin/php /path/to/directoryServer/bin/scheduler.php >> /path/to/private-logs/scheduler.log 2>&1
```

The worker processes pending tasks only. It is safe to invoke every minute; it exits quickly when no work is pending. Failed ICE requests remain pending with a retry delay and are reported in the worker output. The heartbeat only writes a local queue record; it never makes an outbound request or waits for ICE. The manual `php bin/ice-sync.php sync` command remains available for an immediate synchronization.

## Operational boundaries

- Enrollment remains a deliberate one-time CLI operation; it never runs automatically during web requests.
- After enrollment, domain creation/deletion enqueue immediate ICE reconciliation, and Domain Server heartbeats enqueue periodic sync work. A cron invocation of `bin/scheduler.php` is required to execute queued work; without a worker, it remains pending.
- It does not change the ICE address advertised to Overte; configure `default_ice_server_url` separately to the correct public ICE address.
- If the ICE endpoint or certificate changes, update `ice_control_url` and `ice_control_ca_file` before running sync.
- Never delete `data/ice-registration.json` casually. Re-enrollment with the same directory ID is intentionally rejected by the ICE service; token recovery/rotation is a separate administrative operation.


## Discovery endpoint test

From the `directoryServer/` directory, run:

```sh
php -d zend.assertions=1 -d assert.exception=1 tests/ice-server-discovery.php
```

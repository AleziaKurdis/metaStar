# metaStar deployment checklist

This checklist connects the two component installation guides into one deployment sequence. It is intended as a clean-install companion, not a substitute for the detailed steps in those guides.

> **Development status:** completing this checklist does not establish production readiness or prove compatibility with unmodified Overte clients and Domain Servers. The Go ICE implementation still requires real interoperability and NAT traversal testing.

## Deployment layout

The Directory Server and ICE Server are separate services and may run on different machines:

| Component | Host | Public transport |
|---|---|---|
| Directory Server | PHP 8.2+ hosting | HTTPS on the site's web port |
| ICE Server | Linux x86_64 with systemd | UDP 7337 and HTTPS TCP 443 |

One ICE Server can serve multiple Directory Servers. Each Directory Server enrolls independently and receives its own registration token.

## Phase 1 — Install the Directory Server

Follow [Install the Directory Server](install-directory-server.md).

Before continuing, verify:

- [ ] The site uses PHP 8.2+ with the required extensions enabled.
- [ ] HTTPS works for the Directory Server hostname.
- [ ] The web document root points to `directoryServer/public/`, or the root rewrite arrangement is configured safely.
- [ ] `config/local.php` exists and contains the correct public `metaverse_server_url`.
- [ ] `storage_path` is writable by PHP and not publicly accessible.
- [ ] `initial_admin_setup_key` and `place_api_key_encryption_key` are unique random secrets, not example values.
- [ ] The first administrator was created through `/setup/` and can sign in to `/dashboard/`.
- [ ] The public metaverse metadata endpoint responds: `GET /api/v1/metaverse_info`.

Email is optional. Keep `email_enabled` false until the host's mail transport and sender address have been tested.

## Phase 2 — Build and install the ICE Server

Follow [Install the ICE Server](install-ice-server.md).

The current repository does not publish a precompiled ICE binary or release package. Build the Linux x86_64 executable with Go 1.22+ on the target host or a separate build machine, then transfer the complete component directory to the ICE host.

Before continuing, verify:

- [ ] `bin/overte-ice-server` exists and is executable.
- [ ] The installer completed and the `overte-ice` systemd service is active.
- [ ] The generated enrollment secret has been stored securely.
- [ ] TCP 443 and UDP 7337 are allowed by the host firewall.
- [ ] If behind NAT, TCP 443 and UDP 7337 are forwarded to the ICE host.
- [ ] The HTTPS health endpoint responds using the correct trust certificate, for example:

      curl --fail --silent --show-error --cacert /var/lib/overte-ice/tls.crt https://PUBLIC_IP/health

The health endpoint checks the HTTPS control service only. It does not test UDP reachability or Overte interoperability.

## Phase 3 — Connect the Directory Server to ICE

On the Directory Server host:

1. Securely copy the ICE server's **public** TLS certificate to `directoryServer/certificates/ice-server.crt`. Never copy the ICE private key.
2. In `config/local.php`, set `default_ice_server_url` to the public ICE address advertised to Overte and `default_ice_server_port` to `7337`.
3. Set `ice_control_url` to the HTTPS control API origin. With the default listener this is `https://PUBLIC_ICE_IP` on TCP 443, not UDP port 7337. For IPv6, use brackets around the address in the URL.
4. Set `ice_control_ca_file` to the trusted certificate path and choose a stable unique `ice_directory_id`.
5. Confirm `metaverse_server_url` is the public HTTPS URL of this Directory Server.

Then enroll once from the `directoryServer/` directory:

    export OVERTE_ICE_ENROLLMENT_SECRET='THE_SECRET_PRINTED_DURING_ICE_INSTALL'
    php bin/ice-sync.php enroll
    unset OVERTE_ICE_ENROLLMENT_SECRET

Expected result: the command reports successful enrollment and the number of synchronized domains. The issued directory-specific token is saved in the private storage directory as `data/ice-registration.json`.

Do not run enrollment repeatedly. For routine reconciliation use `php bin/ice-sync.php sync`; for a lost local registration token use the documented recovery operation.

## Phase 4 — Enable scheduled synchronization

Configure the Directory Server scheduler worker to run every minute:

    * * * * * /usr/bin/php /path/to/directoryServer/bin/scheduler.php >> /path/to/private-logs/scheduler.log 2>&1

The worker executes queued ICE synchronization outside the HTTP heartbeat request. Without the cron worker, queued work remains pending. The separate `bin/maintenance.php` script handles general Directory Server activity maintenance and is useful on low-traffic installations; it does not replace the ICE scheduler.

## Phase 5 — Verify the integration

- [ ] The Directory Server dashboard's ICE Server section reports the configured endpoint and registration state.
- [ ] `GET /api/v1/ice-server` returns the public ICE address and UDP protocol port expected by Overte.
- [ ] The scheduler can run and reports no pending task when no synchronization is due.
- [ ] After a domain is created or removed, the scheduler processes the queued full domain-list synchronization.
- [ ] The ICE service's authenticated `GET /v1/peers?directory_id=YOUR_DIRECTORY_ID` endpoint can be queried with that Directory Server's registration token.
- [ ] Firewall/router tests confirm that UDP 7337 is reachable from outside the ICE host's network.

An empty active-peer list is not proof of an ICE failure: it can simply mean that no domain currently has a verified, recent heartbeat. Likewise, a successful HTTPS health check or enrollment does not prove that UDP rendezvous or NAT traversal works.

## Common first-install mistakes

| Symptom | Check |
|---|---|
| Installer says the binary is missing | Build `bin/overte-ice-server` and transfer it with the component directory before running the installer |
| ICE enrollment cannot connect | Confirm `ice_control_url` uses HTTPS TCP 443 by default, not UDP 7337 |
| TLS verification fails | Confirm the configured CA/certificate file is readable and trusts the certificate presented for the exact `ice_control_url` hostname or IP |
| Service starts but remote clients cannot reach ICE | Check UDP 7337 firewall and router forwarding separately from TCP 443 |
| Domains are not synchronized after enrollment | Confirm the scheduler cron job runs successfully and inspect its output/log |
| Registration token belongs to another directory | Confirm `ice_directory_id` is stable and matches the saved registration record |

## Operational references

- [Directory Server installation](install-directory-server.md)
- [ICE Server installation](install-ice-server.md)
- [ICE registration and operations](ice-registration.md)
- [ICE TLS certificate setup](../iceServer/docs/tls-certificates.md)
- [ICE enrollment protocol](../iceServer/docs/enrollment.md)
- [Overte interoperability test procedure](../iceServer/docs/overte-interoperability.md)

## Phase 6 — Configure an Overte Linux Domain Server to use this Directory Server

Repeat these steps for each Linux Domain Server. **Each Domain Server must create a new Domain ID for this Directory Server.** Do not reuse a Domain ID that was created by another Directory Server. The new identity is created from the Overte Domain Server interface, not by manually adding a domain through the metaStar dashboard.

### 6.1 Set the Metaverse URL

Edit the Overte service configuration:

    sudo nano /etc/opt/overte/default.conf

Add or update the Metaverse URL:

    HIFI_METAVERSE_URL=https://YOUR_DIRECTORY_SERVER_HOSTNAME

Replace the example URL with the public HTTPS URL of your Directory Server. Keep the other existing settings in this file; do not replace the whole file.

**Saving in nano:**

1. Press `Ctrl + O` (write out / save).
2. Press `Enter` to confirm the filename.
3. Press `Ctrl + X` to exit.

### 6.2 Configure the ICE Server address

Set the ICE server address in the systemd service override:

    sudo systemctl edit overte-domain-server@default.service

Add the following, replacing the example address and port with the public ICE endpoint used by your installation:

    [Service]
    ExecStart=
    ExecStart=/opt/overte/domain-server -i PUBLIC_ICE_ADDRESS:7337

The empty `ExecStart=` line clears the service's original startup command; the following line supplies the replacement command with the ICE server address. Keep the ICE UDP port configured for your ICE Server (7337 in the default installation).

Save and exit nano using `Ctrl + O`, `Enter`, then `Ctrl + X`.

Apply the systemd override:

    sudo systemctl daemon-reload

### 6.3 Create a new Domain ID

1. Start or restart the Overte Domain Server:

       sudo systemctl restart overte-domain-server@default.service

2. Open the Domain Server's administration/settings interface.
3. Use **Create New Domain ID**.
4. When the workflow requests an access token, provide the token issued for this Domain Server by the Directory Server. The token is configured in the Domain Server settings; it is not necessarily stored in `/etc/opt/overte/default.conf`.
5. Complete the creation workflow and allow the Domain Server to upload its public key and report its ICE server address.

**Important:** Do not reuse an old Domain ID from another Directory Server. Create a fresh Domain ID for this Directory Server. Each Domain Server should have its own identity and credentials.

### 6.4 Verify

Check that the service is running:

    sudo systemctl status overte-domain-server@default.service

To follow its logs:

    sudo journalctl -u overte-domain-server@default.service -f

Confirm in the Directory Server dashboard that the new domain appears and receives heartbeats. Also verify that the reported ICE address is correct.

If the public-key upload or ICE-address update reports an authentication error, do not assume that the Metaverse URL or ICE address is wrong. Recheck the access token and complete the **Create New Domain ID** workflow with the appropriate token.


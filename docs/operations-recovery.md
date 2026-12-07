# metaStar operations and recovery guide

This guide is for administrators maintaining an existing metaStar deployment. It complements the [installation guides](install-directory-server.md) and [deployment checklist](deployment-checklist.md).

> **Development status:** metaStar is still under development and is not production-ready. In particular, successful installation, enrollment, or health checks do not prove that unmodified Overte clients and Domain Servers interoperate correctly. Review the current limitations in the [project README](../README.md).

## 1. Know what must be backed up

The Directory Server and ICE Server have separate state and should be backed up independently.

### Directory Server

Back up together:

- The complete private directory configured by `storage_path` (normally `directoryServer/data/`).
- `directoryServer/config/local.php`.
- Any private CA/certificate files used by `ice_control_ca_file`.
- Any other externally stored secrets required by your local configuration.

The data directory contains the JSON collections and operational state, including account/domain/place records, tokens, federation referrals and trust state, scheduler state, and the ICE registration token file. Do not try to back up only selected JSON files: the collections are related.

The Place API key-encryption key in `config/local.php` is especially important. Keep it stable and back it up securely with the data. If it is lost or changed, already-encrypted Place API keys cannot be recovered; affected keys must be rotated.

### ICE Server

Back up these items together on the ICE host:

- `/etc/overte-ice/config.json`
- `/var/lib/overte-ice/registry.json`
- The TLS certificate and private key configured by `tls_cert_file` and `tls_key_file` (by default `/var/lib/overte-ice/tls.crt` and `/var/lib/overte-ice/tls.key`).

The configuration contains the enrollment bootstrap secret. The registry contains enrolled Directory Services and their credential hashes. The certificate and key must remain a matching pair. Treat the entire backup as sensitive.

## 2. Make a consistent backup

For the Directory Server, first pause incoming changes if practical. At minimum, pause the Directory Server cron jobs while taking the backup so that the data directory and configuration are captured together without an active scheduler changing state. If the site cannot be placed in maintenance mode, take the backup during a quiet period and verify the resulting archive.

Example from a shell with access to the deployment:

```sh
tar -czf metastar-directory-backup-$(date +%F-%H%M%S).tar.gz \
  /path/to/directoryServer/data \
  /path/to/directoryServer/config/local.php \
  /path/to/directoryServer/certificates
```

Adjust the paths and omit the certificates directory only if no private trust files are stored there. Protect the archive and transfer it over a secure channel. Do not place backups in the public web directory.

For the ICE Server, stop the service before copying its registry and TLS files:

```sh
sudo systemctl stop overte-ice
sudo tar -czf overte-ice-backup-$(date +%F-%H%M%S).tar.gz \
  /etc/overte-ice \
  /var/lib/overte-ice
sudo systemctl start overte-ice
```

Store backups somewhere separate from the machine being protected. Test restoration periodically on an isolated test instance; an archive that has never been restored is not a verified backup.

## 3. Upgrade the Directory Server

1. Read the release notes and review any configuration or data-format migration notes for the version you are installing.
2. Make a fresh backup of the private data directory, `config/local.php`, and private certificate files.
3. Preserve the existing `config/local.php`. Do not replace it with `config/local.php.example`.
4. Deploy the updated application files from the selected release/commit. Keep the private data directory and configuration outside the public document root.
5. Confirm the hosting PHP version is still 8.2 or newer and that the required extensions are enabled.
6. Check the PHP/web-server error log and sign in to the administrator dashboard.
7. Run the relevant CLI checks and verify the scheduled jobs, as described below.

Do not assume every upgrade is data-format neutral. Follow any migration instructions shipped with that version before allowing normal traffic. If an upgrade fails, put the site into maintenance mode, preserve the failed state for diagnosis, and restore the matching pre-upgrade code, configuration, and data backup as a set.

## 4. Upgrade the ICE Server

The ICE installer preserves an existing `/etc/overte-ice/config.json`; it does not automatically migrate every historical configuration format.

Before upgrading:

1. Read the ICE Server README and release notes for version-specific migration requirements.
2. Back up `/etc/overte-ice/` and `/var/lib/overte-ice/`.
3. Build the new Linux x86_64 executable using the Go version specified by the current installation guide.
4. Stop the service before replacing its executable:

   ```sh
   sudo systemctl stop overte-ice
   ```

5. Deploy the new component files and executable, then run the installer as documented in [Install the ICE Server](install-ice-server.md). Review the existing configuration before accepting any change.
6. Check the service and logs:

   ```sh
   sudo systemctl status overte-ice
   sudo journalctl -u overte-ice -n 100 --no-pager
   ```

7. Verify the HTTPS health endpoint with the configured trusted certificate, then verify the Directory Server can synchronize and inspect its own active peers.

Do not delete the ICE registry, rotate the enrollment secret, replace the TLS key, or change a Directory Server's `ice_directory_id` as a routine upgrade step. These are identity/state changes, not cleanup operations.

## 5. Operate the Directory Server scheduled tasks

The two CLI jobs serve different purposes:

- `php bin/maintenance.php` runs general Directory Server maintenance. It is useful for low-traffic installations.
- `php bin/scheduler.php` processes queued background work, including ICE registration synchronization. Configure it to run every minute.

Example cron entry (adjust paths and PHP executable):

```cron
* * * * * /usr/bin/php /path/to/directoryServer/bin/scheduler.php >> /path/to/private-logs/scheduler.log 2>&1
```

For a low-traffic Directory Server, the separate maintenance job can run every few minutes:

```cron
*/3 * * * * /usr/bin/php /path/to/directoryServer/bin/maintenance.php >> /path/to/private-logs/maintenance.log 2>&1
```

Check the cron service, executable path, file permissions, and output logs if work remains pending. The scheduler is a CLI-only entry point; it is not intended to be invoked through a browser.

## 6. Recover ICE registration

The Directory Server stores its ICE registration token in the private `data/ice-registration.json` file. Do not delete this file as a troubleshooting shortcut.

If the local registration token is lost or must be recovered, use the supported recovery command from the `directoryServer/` directory. The ICE enrollment bootstrap secret must be set in the shell environment:

```sh
export OVERTE_ICE_ENROLLMENT_SECRET='THE_ICE_ENROLLMENT_SECRET'
php bin/ice-sync.php recover
unset OVERTE_ICE_ENROLLMENT_SECRET
```

The command contacts the configured ICE control API and stores the replacement directory-specific token in private storage. Keep the existing `ice_directory_id`, `ice_control_url`, and TLS trust configuration correct. If recovery fails, inspect the CLI error, ICE service logs, TLS trust, and network access to TCP 443 before changing or deleting state.

For normal synchronization, use:

```sh
php bin/ice-sync.php sync
```

For first-time setup only, use `enroll` as described in the [ICE registration guide](ice-registration.md). Do not use first-time enrollment as a substitute for token recovery.

## 7. Diagnose common operational problems

| Symptom | First checks |
|---|---|
| Directory Server returns HTTP 500 | PHP error log, PHP 8.2+, required extensions, readable configuration, writable private storage |
| Dashboard or API cannot read data | Confirm `storage_path` points to the intended private directory and PHP can read/write it; inspect JSON parse errors before restoring a backup |
| Domain changes are not reflected at ICE | Run `php bin/ice-sync.php sync`, then inspect its output and the scheduler log |
| ICE scheduler work remains pending | Confirm the every-minute cron entry invokes `bin/scheduler.php` with the correct PHP and project paths |
| ICE enrollment or recovery fails | Check `ice_control_url` uses HTTPS TCP 443 by default, TLS certificate/hostname trust, firewall access, and the ICE service log |
| HTTPS health check succeeds but no active peers appear | Health checks only the control API. Confirm a Domain Server is sending valid heartbeats to UDP 7337 and review the ICE logs |
| Domain is not reachable through ICE | Check the advertised ICE host and UDP port, router forwarding, host firewall, and live Overte interoperability; enrollment alone does not test UDP rendezvous |
| Federation entry is absent or distrusted | Review the federation admin status and the [federation lifecycle guide](federation-lifecycle.md). Do not edit federation JSON files manually as a first response |
| A configuration error appears after an upgrade | Compare the local configuration with the current example and release notes; merge only required settings rather than replacing the entire file |

## 8. Handle federation state carefully

Federation referrals, trust decisions, cached remote referral data, and the published Federation List are related but distinct state. A distrusted referral is intentionally retained so an administrator can restore it later. It is not a stale record that should be deleted to make the display look clean.

Use the administrator dashboard to distrust or restore a referral. Use the documented federation endpoints and lifecycle guide when diagnosing propagation. Before any manual data repair, make a complete backup of the Directory Server data directory and identify the exact record and behavior involved. Do not delete `federation_state.json` or other JSON files speculatively; doing so can reset timers or remove trust information without fixing the underlying issue.

## 9. Recovery checklist

Before declaring a deployment recovered, verify each applicable item:

- [ ] The Directory Server responds over HTTPS and its public metaverse metadata endpoint works.
- [ ] The administrator can sign in and the expected accounts, domains, and places are present.
- [ ] Private storage and configuration permissions are correct.
- [ ] The ICE service is active and its HTTPS health endpoint responds with TLS verification enabled.
- [ ] The Directory Server's ICE registration is valid and a manual sync succeeds.
- [ ] The scheduler runs and does not leave failed work indefinitely pending.
- [ ] UDP 7337 is reachable from outside the ICE host's network.
- [ ] Federation status is reviewed in the dashboard if federation is enabled.
- [ ] Real Overte Domain Server/client interoperability has been tested separately; successful API checks do not establish it.

## Related documentation

- [End-to-end deployment checklist](deployment-checklist.md)
- [Install the Directory Server](install-directory-server.md)
- [Install the ICE Server](install-ice-server.md)
- [ICE registration and operations](ice-registration.md)
- [Federation lifecycle and trust model](federation-lifecycle.md)
- [Overte ICE interoperability test procedure](../iceServer/docs/overte-interoperability.md)

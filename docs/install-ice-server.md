# Install the metaStar ICE Server

This guide installs the standalone Go ICE service on a Linux host. The ICE Server is independent of the PHP Directory Server and can support multiple Directory Services.

> **Important compatibility warning:** the current ICE implementation is a development prototype. It handles a limited subset of the Overte ICE UDP protocol, does not implement the full reliable UDT transport, and has not been validated end-to-end against unmodified Overte Domain Servers and clients. Do not use it as a production replacement for the official ICE service until live interoperability testing has passed.

## 1. Prepare the host and network

The supplied installer currently supports Linux x86_64 and installs a precompiled binary. The host needs:

- Linux x86_64 with systemd.
- Root/sudo access for installation.
- A public IPv4 or IPv6 address reachable by Overte peers.
- OpenSSL, used to generate the enrollment secret and initial self-signed certificate.
- Firewall and router access for the ICE ports.

Default listeners:

| Transport | Port | Purpose |
|---|---:|---|
| UDP | 7337 | Overte ICE protocol |
| TCP | 443 | HTTPS enrollment, registration, and diagnostics |

The service binds both listeners directly; a web server or reverse proxy is not required. Forward UDP 7337 and TCP 443 from the router to the ICE host, and allow the same ports in the host firewall.

For UFW:

    sudo ufw allow 443/tcp
    sudo ufw allow 7337/udp

If the host is behind NAT, configure router port forwarding as well. A successful local service start does not prove public Internet reachability.

## 2. Obtain and extract the complete package

Use a repository release/package that includes the precompiled executable at iceServer/bin/overte-ice-server, along with the scripts/ and systemd/ directories.

Extract the package on the ICE host. The installer checks for the precompiled binary and exits if it is missing. It currently supports x86_64 only; it does not compile the Go source during installation.

From the extracted iceServer/ directory, run:

    sudo ./scripts/install.sh

## 3. Run the installer

On first installation, the script:

1. Creates the restricted overte-ice system account if it does not exist.
2. Creates /etc/overte-ice/ and /var/lib/overte-ice/ with restricted ownership and permissions.
3. Installs the precompiled binary at /usr/local/bin/overte-ice-server.
4. Prompts for the public IPv4 or IPv6 address to advertise and use in the initial HTTPS certificate.
5. Creates /etc/overte-ice/config.json with UDP 7337, HTTPS control TCP 443, data and TLS paths, and a randomly generated 64-character enrollment secret.
6. Installs and enables the systemd service.

**Save the enrollment secret printed by the installer immediately.** It is the shared bootstrap secret used for first-time Directory Server enrollment. Store it securely. Do not paste it into a public issue, commit it to Git, or place it in a web-accessible file.

The installer preserves an existing /etc/overte-ice/config.json. It does not overwrite existing configuration or rotate its secret on subsequent runs.

## 4. Check the service

Run:

    sudo systemctl status overte-ice
    sudo journalctl -u overte-ice -f

The service runs as the unprivileged overte-ice account. Its systemd unit grants CAP_NET_BIND_SERVICE to bind privileged ports. Persistent registry and TLS files are stored under /var/lib/overte-ice/; configuration is stored under /etc/overte-ice/.

The HTTPS health endpoint is:

    curl --fail --silent --show-error --cacert /var/lib/overte-ice/tls.crt https://PUBLIC_IP/health

The first run generates a self-signed TLS certificate for the configured advertised IP. A client will not trust that certificate automatically; configure the Directory Server to trust it as described below. Do not disable TLS verification to bypass a certificate error.

## 5. Configure TLS trust

For controlled testing, copy the self-signed public certificate securely to the Directory Server host and configure it as the trust file. The Directory Server's ice_control_url must use the same IP address that appears in the certificate.

For a DNS hostname and a publicly trusted certificate, follow [TLS certificate setup](../iceServer/docs/tls-certificates.md). The ICE control hostname can be a DNS name while advertise_ip remains the public IP address used by Overte for UDP.

Keep the ICE private key on the ICE host. Copy only the public certificate or CA certificate to the Directory Server host.

## 6. Enroll a Directory Server

Each Directory Server enrolls separately and receives its own registration token. One ICE service can therefore serve multiple independent Directory Services.

On the PHP Directory Server, configure these values in directoryServer/config/local.php:

    'metaverse_server_url' => 'https://directory.example.org',
    'default_ice_server_url' => 'https://PUBLIC_ICE_IP',
    'default_ice_server_port' => 7337,
    'ice_control_url' => 'https://PUBLIC_ICE_IP',
    'ice_control_ca_file' => dirname(__DIR__) . '/certificates/ice-server.crt',
    'ice_directory_id' => 'a-stable-unique-directory-id',

The settings have different purposes:

- default_ice_server_url is the public ICE address advertised to Overte. Its protocol port is configured separately by default_ice_server_port.
- ice_control_url is the HTTPS control API origin used for enrollment and synchronization. It normally uses TCP 443.
- ice_control_ca_file points to a PEM certificate/CA file trusted by PHP cURL.
- ice_directory_id is a stable unique ID. Do not change it after enrollment.

Create the certificate folder if needed and securely copy the ICE public certificate there. Keep it outside the web document root. See [Directory Server ↔ ICE registration](ice-registration.md) for the full trust and enrollment procedure.

From the Directory Server's directoryServer/ directory, enroll once:

    export OVERTE_ICE_ENROLLMENT_SECRET='THE_SECRET_PRINTED_DURING_ICE_INSTALL'
    php bin/ice-sync.php enroll
    unset OVERTE_ICE_ENROLLMENT_SECRET

The Directory Server stores its individual registration token in its private data/ice-registration.json file. Do not delete this file casually or copy it into public storage.

## 7. Keep domain ownership synchronized

After enrollment, domain creation and deletion enqueue immediate synchronization. Domain heartbeats enqueue periodic synchronization when due. The PHP scheduler worker must run to process the queue; configure it to run every minute:

    * * * * * /usr/bin/php /path/to/directoryServer/bin/scheduler.php >> /path/to/private-logs/scheduler.log 2>&1

You can also request a manual synchronization:

    php bin/ice-sync.php sync

The ICE service replaces the complete domain UUID ownership list for that Directory Server. A registration token is specific to one Directory Server and must not be shared with another.

## 8. Upgrade and recovery cautions

- Review /etc/overte-ice/config.json before upgrading an existing installation, especially older 0.2.0-dev configurations. The installer preserves existing configuration; it does not automatically migrate every old setting.
- Keep backups of the configuration, registry data, TLS certificate/key pair, and enrollment secret.
- Do not change ice_directory_id after enrollment.
- If a Directory Server loses its individual registration token, use the documented recovery operation rather than deleting its local registration file.
- If switching an enrolled Directory Server to a different ICE host, disconnect from the old host while its original ice_control_url is still configured, then configure and enroll with the new host.

For protocol limitations and required live testing, see the [Overte interoperability test procedure](../iceServer/docs/overte-interoperability.md) and the [ICE Server README](../iceServer/README.md).

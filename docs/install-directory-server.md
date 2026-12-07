# Install the metaStar Directory Server

This guide installs the PHP Directory Server on conventional PHP hosting, including shared hosting. It can be installed independently of the Go ICE Server.

> **Project status:** metaStar is under development and is not production-ready. Review the compatibility and security notes in the [project README](../README.md) before exposing an instance publicly.

## 1. Prepare the hosting account

You need:

- PHP 8.2 or newer.
- PHP cURL and OpenSSL extensions (the automated PHP test job runs with these extensions).
- HTTPS enabled for the Directory Server hostname.
- Apache rewrite support for the supplied .htaccess routing, or equivalent routing configured by the host.
- A private writable location for JSON data and configuration.

The application uses native PHP and JSON files. It does not require MySQL, Composer, Node.js, npm, Vue, or a frontend build step.

## 2. Upload the files and set the document root

Upload the complete repository's directoryServer/ directory to the hosting account.

**Recommended:** set the site's document root to directoryServer/public/. Only files in public/ should be served; keep app/, config/, data/, certificates/, and tests/ outside the document root.

If the hosting provider requires the project root to be the document root, the included root .htaccess forwards requests into public/ and blocks several private directories. Apache rewrite support is required. The public/.htaccess file handles front-controller routing. Preserve hosting-specific PHP handler directives already present in .htaccess (for example, a cPanel PHP version handler) when replacing or merging the file. Prefer the public/ document root, especially when storing TLS trust files.

Do not upload a live config/local.php, production data, or private credentials to a public repository.

## 3. Configure the Directory Server

Copy config/local.php.example to config/local.php and edit it. Set at least:

- metaverse_name and metaverse_nick_name — display names.
- metaverse_server_url — public HTTPS base URL of this Directory Server.
- storage_path — private writable JSON storage directory. The default is directoryServer/data; use a path outside the document root.
- base_admin_account — username reserved for the first administrator.
- initial_admin_setup_key — a private random secret of at least 32 characters.

Generate the setup key and Place API key-encryption key with PHP:

    php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"

Set the generated 64-character hexadecimal value as initial_admin_setup_key. Also set place_api_key_encryption_key to a separate generated value. This second key is required for creating or rotating Place API keys. Keep it stable and include it in secure backups; losing it makes encrypted Place keys unrecoverable.

Example of the essential configuration (merge these entries into the returned PHP array; retain other settings you need):

    return [
        'metaverse_name' => 'My Overte Metaverse',
        'metaverse_nick_name' => 'My Metaverse',
        'metaverse_server_url' => 'https://directory.example.org',
        'storage_path' => dirname(__DIR__) . '/data',
        'base_admin_account' => 'admin',
        'initial_admin_setup_key' => 'REPLACE_WITH_A_RANDOM_64_CHARACTER_SECRET',
        'place_api_key_encryption_key' => 'REPLACE_WITH_A_DIFFERENT_64_HEX_CHARACTER_KEY',
    ];

Do not commit the real local.php, either secret, or any private data.

## 4. Set storage permissions

The PHP process must be able to create and update files in storage_path. A typical starting permission is 750 or 770, depending on the hosting account's PHP user and group.

Keep the data directory outside the public document root. It contains account records, domains, places, tokens, sessions, relationship requests, scheduler state, and other private JSON collections. Back up the complete directory.

## 5. Create the first administrator

1. Open https://directory.example.org/setup/.
2. Enter the configured setup key, administrator email address, and a password of at least 12 characters.
3. Complete setup and sign in at /login/.
4. Open /dashboard/ to verify administrator access.

Initial setup is available only while the account store is empty and the setup key is configured. Once the first account is created, setup is permanently disabled for that data store. Keep the setup key private even after setup.

Normal visitors can register at /register/ and sign in at /login/. Regular accounts are sent to /account/; administrators are sent to /dashboard/.

## 6. Configure email (optional)

Email verification and password recovery use PHP's native mail() transport. The base configuration and example local configuration keep email disabled. Configure the host's mail transport and a valid sender address before enabling it.

In config/local.php, set email_enabled to true only after testing the host mail transport, then review email_from, email_from_name, email_verification_enabled, and password_reset_url. Email verification is a separate switch; leave it disabled until verification links have also been tested.

## 7. Maintenance and background tasks

Normal Directory Server maintenance is request-driven and throttled. It runs through the regular PHP request handler, including when the Directory Server receives Domain Server heartbeat requests or someone accesses the Admin Dashboard. No cron job or permanently running process is needed for this maintenance.

If an instance has no domains and receives no requests, maintenance simply remains idle until another request arrives. This is intentional; there is no need to run maintenance continuously for an inactive Directory Server.

The optional `bin/maintenance.php` command can also be run manually from the command line when needed.

If you connect this Directory Server to the metaStar ICE Server, its queued registration and synchronization tasks are handled separately. Configure the ICE scheduler worker as described in [ICE registration and operations](ice-registration.md); that worker does require scheduled execution.

## 8. Verify the installation

- Open the public welcome page at /.
- Sign in to /dashboard/ and confirm the first administrator is recognized.
- Check the public metadata endpoint: GET /api/v1/metaverse_info.
- Check the public ICE discovery endpoint after configuring an advertised ICE address: GET /api/v1/ice-server.
- Confirm data/ and config/local.php cannot be downloaded through the web server.
- Review the PHP error log if a request returns HTTP 500.

The Directory Server supports the Overte-compatible /server URL prefix in addition to root-level API paths.

## 9. Backups and upgrades

Back up together:

- The complete private data/ directory.
- config/local.php.
- The Place API key-encryption key and other secret material needed to decrypt or authenticate stored data.
- Any private CA/certificate files configured for outbound ICE control API verification.

Keep backups private and test restoration. Do not change or regenerate the Place API key-encryption key during an upgrade.

For endpoint details and example requests, see the [API reference](api-reference.md) and [API usage examples](api-usage-examples.md). For component features and compatibility notes, see the [Directory Server README](../directoryServer/README.md).

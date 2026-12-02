# Federation referral groundwork

This milestone adds the first administrative layer for directory federation. It does not synchronize accounts, domains, Places, or presence between directories.

## Local metaverse metadata

Configure these optional values in `directoryServer/config/local.php`:

```php
return [
    'metaverse_description' => 'A short description of this metaverse.',
    'default_place' => 'The public landing Place name or URL.',
];
```

The values are exposed by both `/api/metaverse_info` and `/api/v1/metaverse_info` as `metaverse_description` and `default_place`. Existing metaverse information fields remain unchanged.

## Administrator referrals

Administrators can add and remove referral URLs in the dashboard's Federation section. Referral URLs must use HTTPS on the standard port. When a referral is added, the Directory Server verifies that its public `/api/v1/metaverse_info` endpoint can be reached.

The referral list stores the remote base URL. Remote metaverse name, nickname, description, and default Place are fetched from the referral when the Federation section is loaded; they are not copied into local records. An unavailable referral remains in the list and is shown as unavailable until it responds again or an administrator removes it.

Remote lookups reject private/reserved IPv4 destinations, disable redirects, validate TLS certificates, and use short connection and request timeouts. This is intended to prevent the referral feature from becoming an arbitrary internal-network request proxy.

## Public referral discovery

`GET /api/v1/federation/referral` is publicly accessible and returns the URLs in this Directory Server's local referral list:

```json
{
    "status": "success",
    "data": {
        "referrals": [
            "https://directory-one.example",
            "https://directory-two.example"
        ]
    }
}
```

Only referral URLs are exposed. Local referral IDs, creation timestamps, and remote metaverse metadata are not included. The endpoint reads the local list directly and does not contact the referred servers, so unavailable referrals remain discoverable for moderation and contact purposes.

## Local Federation List

A domain heartbeat calls the local `propagationProcess`. Its first stage, `manageCurrentDirectory`, maintains this Directory Server's own entry in the `federation` collection:

- `node`: this Directory Server's public base URL.
- `name`: the configured metaverse name.
- `description`: the configured metaverse description.
- `default_place`: the configured default Place.
- `whenModified`: UTC timestamp of the last insertion or metadata change.

A missing entry is inserted. An existing entry is updated, including its timestamp, only when one of the four advertised values changes. An unchanged entry keeps its existing timestamp. This stage performs local storage operations only; the later `TimerLoopPropagation` stage is not implemented yet.

The administrator Federation section displays the stored Federation List locally. It does not fetch remote metadata for these entries or trigger propagation.

The public `GET /api/v1/federation` endpoint returns an array of objects containing only `node`, `name`, `description`, and `default_place`. Internal IDs and `whenModified` are not exposed:

```json
[
    {
        "node": "https://directory-one.example",
        "name": "Directory One",
        "description": "A directory server.",
        "default_place": "Welcome"
    }
]
```

## Not included

- Account, domain, Place, or presence synchronization.
- Automatic referral discovery or reciprocal trust.
- Timer-based propagation to other Federation List members (the future `TimerLoopPropagation` stage).
- Changes to Overte clients or Domain Servers.

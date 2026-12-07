# metaStar architecture

## Components

### Directory Server

The PHP 8.2+ Directory Server owns account, domain, place, user-activity, and directory metadata. It is designed to run on conventional PHP hosting. It also exposes the federation API and integrates with the ICE Server through a separate authenticated HTTPS control API.

### ICE Server

The standalone Go ICE Server provides Overte's rendezvous/peer-coordination protocol over UDP and a separate authenticated HTTPS control interface for Directory Services. It is intended to run on a Linux host reachable from the public Internet.

**Compatibility status:** the Go implementation is still under development. Its current packet implementation covers a limited subset of the Overte ICE protocol. It does not implement the full reliable UDT transport and has not yet been validated end-to-end against unmodified Overte Domain Servers and clients. Source-level tests are not proof of interoperability. Do not treat the ICE service as a production replacement until live interoperability testing has passed.

## System overview

The following diagram shows the service boundaries and the two independent relationships: Directory Server federation and Directory-to-ICE registration.

```mermaid
flowchart LR
    Client["Overte clients and Domain Servers"]
    DS["PHP Directory Server"]
    OtherDS["Other Directory Servers"]
    ICE["Go ICE Server"]

    Client <-->|"HTTPS: Directory API"| DS
    DS <-->|"HTTPS: federation API"| OtherDS
    DS -->|"HTTPS: enroll / register / peers"| ICE
    Client <-->|"UDP: ICE protocol"| ICE
```

## Deployment separation

The Directory Server and ICE Server are independent processes and may run on different machines and networks. Multiple independently operated Directory Servers can register with one ICE Server. The Directory Server can also federate with other Directory Servers independently of the ICE service.

Typical network roles:

- Directory Server: public HTTPS endpoint used by Overte clients, Domain Servers, and other directories.
- ICE Server UDP listener: UDP 7337 by default, used by the Overte ICE protocol.
- ICE Server control listener: HTTPS TCP 443 by default, used by Directory Services for enrollment and synchronization.

TCP 443 and UDP 7337 are different transport namespaces. Router forwarding and host firewall rules must be configured independently. The Go service binds these listeners directly; a reverse proxy is not required by the documented deployment.

## Federation

Federation is managed by each Directory Server through its local referral list. A referral expresses a local decision to refer to another Directory Server; it does not automatically establish a reciprocal relationship.

The public Federation List is consumed by the Overte Places experience. The public Referral endpoint publishes referral URLs that are eligible for propagation. Propagation requests identify the requesting Directory Server and are accepted only when that node is recognized through the local Federation List or referral records.

The federation graph is based on reciprocal referrals. A server is not considered reciprocally linked merely because another server lists it. The local trust state distinguishes trusted, non-reciprocal, and distrusted referrals. A failed remote request is inconclusive and must not be treated as proof of distrust. Restoring a distrusted referral restores local authorization but does not itself prove reciprocity.

Federation notification emails are separate from federation trust. A referral request can notify remote administrators, but it does not create a reciprocal referral or change trust status.

For the operational sequence, trust-state definitions, propagation behavior, and restoration procedure, see the [federation lifecycle and trust model](federation-lifecycle.md). The complete route inventory is in the [API reference](api-reference.md), with copyable examples in the [API usage guide](api-usage-examples.md).

## ICE registration and domain ownership

The ICE Server maintains a mapping from each registered domain UUID to the Directory Service that owns it. Conflicting ownership claims must be rejected. Each Directory Service receives its own registration token, which is revocable.

First-time enrollment uses a shared bootstrap secret and returns a directory-specific registration token. Subsequent synchronization uses that token and submits the complete current domain UUID list. An empty list releases all domain UUID ownership for that directory while retaining the directory registration. Unregistering revokes the registration and releases its ownership.

The PHP Directory Server keeps the ICE registration token in private storage. Domain creation/deletion and periodic heartbeat processing queue local reconciliation work. A CLI scheduler worker performs outbound HTTPS calls, allowing failed work to be retried without making HTTP heartbeat requests wait for the ICE service.

For enrollment, certificate setup, and scheduled synchronization, see [ICE registration and operations](ice-registration.md).

## Security boundaries

- Keep account tokens, domain API keys, ICE bootstrap secrets, and ICE registration tokens private.
- Keep TLS private keys outside web-accessible directories.
- Keep certificate and hostname verification enabled for the ICE control API.
- Treat the ICE bootstrap secret as an administrative enrollment capability.
- The ICE control API must authenticate Directory Services and enforce domain UUID ownership.
- The ICE UDP query protocol does not authenticate the requesting client in the current Overte protocol. The implementation applies rate limiting as an abuse-control measure, not as client authentication.

## Non-goals

- Relaying normal world traffic.
- Replacing or modifying Overte client and Domain Server protocols without source-level evidence that a change is unavoidable.
- Treating a passing unit test or a successful build as proof of end-to-end interoperability.

# metaStar documentation

This directory contains documentation shared by the Directory Server and ICE Server.

## Start here

- [End-to-end deployment checklist](deployment-checklist.md)
- [Operations and recovery guide](operations-recovery.md)
- [Install the Directory Server](install-directory-server.md)
- [Install the ICE Server](install-ice-server.md)
- [Project overview and status](../README.md)
- [Architecture](architecture.md)
- [Federation lifecycle](federation-lifecycle.md)
- [API reference](api-reference.md)
- [API usage examples](api-usage-examples.md)
- [Directory Server ↔ ICE registration and operations](ice-registration.md)

## Component documentation


- [Directory Server README](../directoryServer/README.md)
- [ICE Server README](../iceServer/README.md)
- [ICE enrollment protocol](../iceServer/docs/enrollment.md)
- [ICE TLS certificates](../iceServer/docs/tls-certificates.md)
- [ICE protocol notes](../iceServer/docs/protocol-notes.md)
- [ICE UDP ingress and queueing](../iceServer/docs/udp-ingress.md)
- [ICE heartbeat security and rate limiting](../iceServer/docs/heartbeat-security.md)
- [Overte interoperability test procedure](../iceServer/docs/overte-interoperability.md)

## Documentation principles

The repository contains two independently deployable services. Their APIs and deployment procedures are documented separately, even where they cooperate.

The implementation is the source of truth for endpoint behavior. The API reference identifies the component that owns each endpoint and distinguishes public routes from authenticated or administrator-only routes. The API usage examples show requests and response shapes derived from the current handlers and operator documentation. The federation lifecycle guide explains the referral, reciprocity, trust, graph-refresh, and restoration process. Where behavior is not yet verified against unmodified Overte binaries, the documentation says so explicitly.

Diagrams and other shared visual assets belong in [images/](images/). Prefer source-controlled, editable diagram formats (for example Mermaid in Markdown) when a rendered image is not necessary.

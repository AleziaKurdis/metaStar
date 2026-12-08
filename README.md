<!--
Copyright Alezia Kurdis, 2026.
SPDX-License-Identifier: Apache-2.0
-->
<p align="center">
<img src="docs/images/logo-metaStar-white.svg#gh-dark-mode-only" alt="metaStar" width="300">
<img src="docs/images/logo-metaStar-black.svg#gh-light-mode-only" alt="metaStar" width="300">
</p>

# metaStar

Independent infrastructure for the Overte metaverse.

<img src="docs/images/Directory Server Infographic.jpg" alt="metaStar - Directory Server Infographic" width="100%">
<img src="docs/images/Ice Server Infographic.jpg" alt="metaStar - Ice Server Infographic" width="100%">
<img src="docs/images/Federation Service Network Infographic.jpg" alt="metaStar - Federation Service Network Infographic" width="100%">

metaStar is organized as a monorepo with two independently deployable services:

- **`directoryServer/`** — PHP 8.2+ Directory Service intended for conventional PHP hosting.
- **`iceServer/`** — standalone Go ICE service intended for a Linux host with public UDP reachability.

The services are developed together but do not need to run on the same machine. One ICE service is intended to support multiple independent Directory Services.

<img src="docs/images/metaStar - Admin UI.jpg" alt="metaStar - Admin UI" width="49%"> <img src="docs/images/metaStar - User UI.jpg" alt="metaStar - User UI" width="40%">

## Origins and AI-assisted development

The metaStar Directory Server began as a rewrite of the [Iamus project](https://github.com/overte-org/iamus), the metaverse directory server used by Overte. The goal was to reimplement and extend that directory-service functionality as an independently maintainable PHP project, while keeping compatibility with the Overte ecosystem in mind.

AI tools have assisted the development of metaStar, including code analysis, implementation, documentation, and testing support. The project remains human-directed: design choices, review, integration, and validation are carried out as part of the project's development process. AI assistance is disclosed here as part of the project's origins and development approach.

## Project status

**Development only. Not production-ready.** The current Go ICE implementation is an early prototype. Compatibility with unmodified Overte Domain Servers and clients must be demonstrated using real protocol interoperability tests before it can replace the official ICE service. Do not expose an unreviewed development service as a production endpoint.

## Documentation

Start with the [documentation index](docs/README.md).

- [Deployment checklist](docs/deployment-checklist.md)
- [Operations and recovery guide](docs/operations-recovery.md)
- [Installation: Directory Server](docs/install-directory-server.md)
- [Installation: ICE Server](docs/install-ice-server.md)
- [Architecture](docs/architecture.md)
- [Federation lifecycle and trust model](docs/federation-lifecycle.md)
- [API reference](docs/api-reference.md)
- [API usage examples](docs/api-usage-examples.md)
- [Directory Server ↔ ICE registration and operations](docs/ice-registration.md)
- [Directory Server component guide](directoryServer/README.md)
- [ICE Server component guide](iceServer/README.md)

## Current Overte integration limitations

The Directory Server and ICE components expose the discovery and federation APIs needed for the intended multi-directory architecture, but the corresponding integration is not yet complete in the unmodified Overte applications:

- **ICE server discovery:** metaStar provides `GET /api/v1/ice-server` so a Domain Server can obtain the public ICE hostname and UDP port from its configured Directory Server. The current Overte Domain Server integration does not yet reliably use this Directory-Server-provided value in place of its existing ICE-server configuration/lookup behavior. A compatible Domain Server change is still required; configuring metaStar alone does not make an unmodified Domain Server discover a different ICE server automatically.
- **Cross-Directory-Server Place navigation:** the current Overte Interface cannot yet select or follow a different Directory Server and resolve a Place name against that remote Directory Server as part of navigation. metaStar federation can publish directory and Place discovery data, but this client-side navigation and name-resolution flow is not yet implemented end to end in the unmodified Interface.

These are integration limitations in the Overte Domain Server and Interface, not evidence that the metaStar endpoints are unavailable. Until the corresponding Overte-side changes are implemented and tested, a federated Directory Server list should not be interpreted as complete cross-directory teleport/navigation support.

## Repository layout

```text
metaStar/
├── directoryServer/   # PHP Directory Service
├── iceServer/         # Go ICE service
├── docs/              # Cross-component architecture and operations
└── .github/workflows/ # Automated checks
```

## Development requirements

### Directory Server

- PHP 8.2 or newer
- Required PHP extensions documented in `directoryServer/README.md`
- No Node.js, Composer, npm, Vue, or frontend build step is required by this project

### ICE Server

- Go toolchain for development and tests
- Linux x86_64 host for deployment and runtime testing
- Runtime installation should not require Go or a compiler

See `iceServer/README.md` for the current prototype's actual capabilities and limitations.

## Security and deployment

- Never commit live credentials, enrollment secrets, registration tokens, TLS private keys, private domain data, or production databases.
- Keep the ICE control API authenticated and protect its transport with correctly validated TLS before exposing it publicly.
- Do not disable TLS certificate verification to work around a certificate problem.
- Router forwarding and host firewall rules must be documented and tested separately from application-level tests.

## Versioning

The Directory Server and ICE Server can evolve independently. A metaStar release should identify the exact component versions it contains. Cross-component API changes must be documented in `docs/`.

## License

See `LICENSE` and the component-specific notices. The ICE component retains its upstream attribution and license notices.

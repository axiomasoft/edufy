# Package integrations matrix

Edufy runs fourteen Laravel service applications. Each database-owning service manages its PostgreSQL schema and publishes its wire contracts under `contracts/<owner>`. Admin and Student are schema-less BFFs. The qualification manifest covers the fifteen repositories below. Package revisions come from the private-package manifest and application Composer locks. The candidate and preflight revisions come from the qualification SHA manifest.

| Repository | Package version or revision source | Edufy owner and PostgreSQL schema | Integration surface |
| --- | --- | --- | --- |
| Edufy | `CANDIDATE_SHA` | Twelve owner schemas, plus the shared `integration` carrier | `packages/wire`, service manifests, owner HTTP and event contracts, K1 canonical identity and K2 binding |
| Agelto | Immutable preflight SHA | Compatibility reference | `PricingSnapshot`, `ProviderUsage`, and the AgentHub receipt format |
| Packman | 0.1.2 | PHP composition across all 14 apps | Package plugins, schema descriptors and app-owned migrations |
| Tenant | 1.0.0 | Scoped execution in the owner applications | Tenant context, request identity and restoration across worker boundaries |
| ControLLM | 0.1.0 | AiCore under `ai`, quota adapter under `commerce` | Signed rate cards, receipt normalization and metering, `ai.runs.*`, `ai.controllm.*`, and `commerce.reservations.*_v2` |
| Tariffler | 0.1.0 | Billing under `commerce`, `trf_*` | `commerce.entitlements.check_many`, quota delegation, funding grants, reservation dispatch and usage settlement |
| Billium | 0.1.0 | Billing under `commerce`, `billium_*` | Payment execution and callback custody, ledger, fiscal/legal documents, and `commerce.payments.reconcile` |
| Commerz | 0.1.0 | Marketplace under `commerce`, `cmz_*` | Cart/order groups, B2B quotations, payment and refund lookup, subscription events and fulfillment |
| Chatom | 1.0.0 | Messenger under `community` | Messaging, forums, polls, voice messages and canonical Reverb channels |
| SocKit | 0.1.0 | Social under `community` | Posts, groups and reactions, privacy checks and the publication bridge to Messenger |
| Vaulter | `dev-main`, pinned commit | Files under `files`, `v_*` and `att_*` | Encrypted CAS and scanning, immutable storage, read grants, statutory retention and K2 binding |
| Vaulter Editor Pro | `dev-main`, pinned commit | Files under `files` | Editor exchange, document revisions, review pins and DOCX/PDF workflows |
| Vaulter Sheets | `dev-main`, pinned commit | Files under `files` | Workbook exchange, UUID room keys, server-side calculation and CSV export |
| Vaulter Collaboration | `dev-main`, pinned commit | Files under `files` | Scoped realtime sessions, UUID principals and revocation on ACL change |
| Vaulter AI | `dev-main`, pinned commit | Files under `files`, with AiCore and Billing via Wire | Document/workbook AI, tenant-scoped context, live entitlement checks, metering and delegated streaming |

The owner schemas are `ai`, `commerce`, `community`, `content`, `files`, `government`, `identity`, `moderation`, `notifications`, `platform`, `public`, and `school`. Agelto supplies compatibility inputs from its separate checkout. Tariffler’s historical E3.1 worktree is represented by metadata on the Tariffler entry. ControLLM has an explicit null `base_sha` and a signed P2.1 `created_sha`.

`files_runtime` operates the Vaulter lifecycle. `files_k2` is a PostgreSQL NOLOGIN role that owns the K2 binding function. The probe verifies its effective role and the database denial of direct Vaulter deletion.

The PostgreSQL 19 allocation is 68 connections across service processes and 53 additional allocations at `max_connections=150`. The relay allocation includes Billium, Commerz, SocKit and Vaulter, and the service allocation includes Community Reverb.

See the [private-package pins](https://github.com/axiomasoft/edufy/blob/main/architecture/manifests/private-packages.json), [data ownership manifest](https://github.com/axiomasoft/edufy/blob/main/architecture/manifests/data-ownership.json), [resource budget](https://github.com/axiomasoft/edufy/blob/main/architecture/manifests/resource-budgets.json), [wire contracts](https://github.com/axiomasoft/edufy/blob/main/contracts/README.md), and [upstreams closure plan](https://github.com/axiomasoft/edufy/blob/main/plans/blockers-and-upstreams-closure-plan.md).

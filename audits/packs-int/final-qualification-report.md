# Packs integration qualification

Release qualification is pending the supervisor’s run against the immutable `CANDIDATE_SHA` and two independent approvals. The evidence paths below are relative to `OUT_DIR` and identify the receipts expected from that run. Each block writes its own stdout, stderr and process exit code.

| Block | Required evidence | Candidate result |
| --- | --- | --- |
| 1 | `block-1.{out,err,exit}`, fresh private checkouts, W1–W11, manifest and 14 offline locks | Pending |
| 2 | `contracts-compat.json`, `compat-meta.json`, Deptrac and `isolation/<service>.json` for all 14 services | Pending |
| 3 | `db/clean-install-proof.json`, `db/verify.json`, `db/pg19-rls-probe.json`, `db/matrix-after-2x-grants.json`, K1, K2, Vaulter and Reverb evidence | Pending |
| 4 | `matrix/crash-recovery-drill.json` and its recorded exit code | Pending |
| 5 | Two exact batch directories, the Admin and Student component receipts, and `matrix-report.json` | Pending |
| 6 | Resource budget, full gate and `multi-repo-sha-manifest.json` for all 15 repositories | Pending |

| Astra proof | Runtime verification | Candidate receipt |
| --- | --- | --- |
| 1 | Fresh private checkouts, a new PG19 clean-install database, 51-role catalog and matrix, K1 and K2 on their native run database, and 14/14 isolation | `summary.json` proof 1, `db/clean-install-proof.json`, `db/db-proof-k1.json`, `db/db-proof-k2.json` |
| 2 | Agelto pricing and terminal AgentHub receipt, real Wire and Tariffler replay, retained hold, exact settlement, and Billium/Commerz recovery after an interrupted provider reply | `matrix/crash-recovery-drill.json` |
| 3 | Wrapped-DEK storage, matching SHA-256 from the decrypting stream URL, statutory hold, three 423 responses and purge of an unlocked file | `db/vaulter-probe.json` |

## Pre-candidate findings

- The W11 schema validates three- and four-segment HTTP operation IDs. The workspace command then reaches an existing fatal call at `tools/bin/workspace:269`. It passes five arguments to the six-argument `servicePrivateClosure()`. Its W3 table-name pattern also exceeds PCRE’s compiled size limit in this checkout.
- Platform still locks `brick/math` at 0.18.0 under the existing version exception. The Block 1 requirement is 1.x for all fourteen applications.
- The two frozen batch manifests use filters that miss existing names such as `test_e2e15_subscription_and_echo_broadcast_use_the_same_canonical_channels`. They also omit the SchoolOrg selectors needed for the live E2E-24 and both S25 checks. Block 5 treats incomplete evidence as a qualification failure.
- The existing `.private/agentools-platform` checkout is at `1a976ac`. The private package manifest requires `c35c276`. The fetch negative tests passed 26/26 locally.
- Agelto HEAD matches its preflight SHA. Preflight recorded tracked and untracked user changes in this read-only checkout. The collector records its worktree status and requires the parity source directories to be clean for Section 4. The other repositories require a completely clean worktree.
- Docker API access was denied in the executor sandbox. A fresh local PostgreSQL 19 instance could not open a TCP or Unix socket in the same sandbox. The Wire contract doubles and Admin PHPStan probe also failed at socket startup. PostgreSQL-backed assertions, 14/14 isolation, and the full Tier 3 run remain pending.

All 15 package pins were fetched into an empty offline checkout and verified there. The manifest consistency check, contract validation and contract export checks passed locally. The nonempty N‑1 comparison covered 103 operations and 58 events with zero breaks or errors. The Agelto/ControLLM parity smoke check returned the same exact provider charge of `0.00001100 USD`.

## Scenario evidence register

Each row maps to `matrix-report.json` under `scenarios[]`. On acceptance, that entry identifies the retained JUnit receipt, executed tests, and any required split checks. The source matrix is [the executable scenario manifest](../../tools/tests/packs-int-scenario-manifest.json).

| Scenario | Required evidence | Status |
| --- | --- | --- |
| E2E-01 | Ministry annual budget to 12 monthly grants and delegated school sublimits without PII | Pending |
| E2E-02 | State school jurisdiction transfer (gov.school.jurisdiction_changed) and out-of-order revision handling | Pending |
| E2E-03 | Delegated plus topup spillover across rank=1 ministry and rank=2 school topup pools with reverse release | Pending |
| E2E-04 | Overage signed ai.usage.window_closed to Billium invoice/act (22% VAT) and Vaulter 402-FZ legal hold | Pending |
| E2E-05 | Private self_pay school cascading class-to-student daily sublimit with IANA timezone reset | Pending |
| E2E-06 | Parent home_homework vs school_lesson pool isolation across GPT, Gemini and Loqum voice in scale-4 credits | Pending |
| E2E-07 | Private tutor course listing and tutor_pack sale with 54-FZ fiscal receipt and tutor.seconds@v1 grant | Pending |
| E2E-08 | Multi-seller cart placement coordinator (1 order_group + 3 orders) with PG cart exclusivity and line fulfillments | Pending |
| E2E-09 | School public portal combining Showcase, isolated Commerz storefront, SocKit Posts::readMany and Vaulter | Pending |
| E2E-10 | B2B/B2G procurement QuoteRequest -> ApprovalFlow -> BilliumB2bInvoiceGateway -> bank statement reconcile | Pending |
| E2E-11 | Hard-stop budget_preview and 11-modality OutputClampingCalculator combined output+reasoning cap enforcement | Pending |
| E2E-12 | authorize_dispatch WireResult::$replayed + local CAS, worker crash recovery and late verified receipt overdraft/refund | Pending |
| E2E-13 | YooKassa unknown payment recovery via CallbackCustody, inventory and UTC-microsecond HMAC AbsenceCertificate | Pending |
| E2E-14 | Pre-PSP AI credit-pack refund freeze binding, partial/full voidGrant, findRefund recovery and CreditNote/54-FZ | Pending |
| E2E-15 | Chatom + Reverb: edufy.file-ref, messenger.hide, subject erasure orchestrator, multi-recipient durable push | Pending |
| E2E-16 | SocKit post -> Moderation prescreen -> posts.published -> BridgeEventIngestor (UUIDv7) -> chatom-forum visibility sync | Pending |
| E2E-17 | CRM enrollment saga: ApproveRequest -> shw_enrollment_order_sagas -> crm_school_vault -> ActivateRequest -> Marketplace/Billium | Pending |
| E2E-18 | ControLLM bit-exact parity against real Agelto PricingSnapshot, ProviderUsage and AgentHubReceiptPolicy fixtures | Pending |
| E2E-19 | 8-wave credit-account cutover to Tariffler with N-1 in-flight settlement and exact grant_void-aware rollback | Pending |
| E2E-20 | Admin BFF (scoped staff exchange, --no-dev), Student BFF (4 live relays + schema-valid submitTurn) and Public BFF | Pending |
| E2E-21 | Vaulter Editor-Pro DOCX redline/comment in crm_school_vault -> pinned revision -> PDF under 402-FZ legal hold | Pending |
| E2E-22 | Vaulter Sheets budget/quota formulas (runtime :3100 + public WSS realtime) with CSV formula-injection defense | Pending |
| E2E-23 | Vaulter Collaboration (Hocuspocus) co-editing and immediate session revocation on enrollment close / ACL revoke | Pending |
| E2E-24 | LIVE Vaulter AI assistant in crm_school_vault through live AiCore (ControLLM) and live Commerce (check_many + reserve_v2) | Pending |
| S1 | No axiomasoft/tenant-postgres or laravel-pg-database and tenant.facilities.database === false | Pending |
| S2 | SafeTenantRuntime poison-on-restore-failure blocks subsequent request in process | Pending |
| S3 | PG19 K1/K2 and shared RuntimeGrants ACL declaration after 2x db grants commerce + db matrix | Pending |
| S4 | Cross-tenant and cross-seller isolation across TenantSqlGuard, Vaulter, Commerz and 4-group Billium RLS | Pending |
| S5 | RF requisites validator and SQL CHECK reject malformed INN/BIK/EKS/treasury/NULL account_kind and accept regional+Moscow UFK | Pending |
| S6 | 15-cell school ownership/funding matrix rejects private+ministry_delegated, public+self_pay and pending_classification spend | Pending |
| S7 | Ed25519 RateCardSnapshot signature, valid_until and allowed_models tamper rejection | Pending |
| S8 | Zero float arithmetic and 10^12 token precision / 16-digit Agelto FinancialAmount parity | Pending |
| S9 | Overdraft rejection without verified evidence_hash bound to (reservation, attempt, fence) | Pending |
| S10 | SweepReservations keeps dispatching hold deducted in pending_reconciliation on timeout | Pending |
| S11 | 402-FZ legal hold blocks trash/purge/delete/deleteDrive/purgeDriveFinish (423 Locked) including concurrent hold-vs-purge race | Pending |
| S12 | ClamAvContentScanner blocks pending/infected files and enforces decrypting stream_url (no direct S3 URL) | Pending |
| S13 | Split Wire-in-TX guard: (a) adapter pre-TX LogicException with 0 HTTP calls AND (b) direct WireClient::call() wire.in_transaction with 0 HTTP calls | Pending |
| S14 | 20-connection concurrent PostgreSQL barrier stress on shared Ministry pool and nested sublimits (0 deadlocks, exact balance) | Pending |
| S15 | Commerz SchoolChannelIsolationGuard blocks cross-school reads/writes on products, prices, orders and B2B quotes | Pending |
| S16 | Minor without parental consent denied by PurchaseAdmissionPort::admit() across Marketplace and Commerz checkout | Pending |
| S17 | Paid tariff never relaxes 7-row social.php PrivacyFloor; production container denies minor on school_public/platform_announcements and foreign contours | Pending |
| S18 | Crisis events (ai_crisis_events), moderation and reads stay 100% operational at zero balance or Commerce 503 while paid add-ons fail closed | Pending |
| S19 | ai_agent publishing to SocKit strictly rejected by EdufySocKitActorResolver and EdufySocKitRoleAuthorizer | Pending |
| S20 | FakeProviderGuard and FakeDriverGuard fail boot under APP_ENV=production with production_fake_forbidden | Pending |
| S21 | packman.schema.auto_load_migrations === false and zero vendor/axiomasoft/* paths in Migrator::paths() across all 12 owner services | Pending |
| S22 | Strict isolation of school_lesson, home_homework and tutor_workspace service_context with 403 on unauthorized spoof | Pending |
| S23 | Zero student PII in Ministry SpendAnalytics and ExplainAccess aggregates | Pending |
| S24 | 14-service isolation (including admin.phpstan.scanned_php_files > 0), package allowlist and Deptrac clean | Pending |
| S25 | Vaulter Collaboration/Sheets: (a) 100% UUID host-key safety & room isolation AND (b) CSV formula injection neutralization (=, +, -, @) | Pending |
| S26 | Vaulter AI denies unentitled/zero-credit/revoked calls before LLM egress and blocks cross-school document context | Pending |

## Candidate sign-off

The supervisor records the exact candidate, completed summary, 15-repository SHA manifest, changed-files inventory and both independent approvals in the release evidence. The signed candidate can then advance by fast-forward. The external signature record belongs in `storage/hybrid/packs-int/PROGRESS.md`.

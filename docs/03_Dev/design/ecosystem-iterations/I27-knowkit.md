# I27 — KnowKit candidate intake for Edufy Knowledge

Date: 2026-11-07. Evidence level: **DOC/STATIC candidate assessment** under
N0.2/N0.3 of the existing ECOSYSTEM-EVOLUTION programme. KnowKit supplies a
relevant catalog/metadata subset and explicit architectural contracts. **No
inspected Edufy decision adopts KnowKit as its Knowledge provider.** M.1 remains
partial; M.2/M.3 and dependent runtime admission remain open. This assessment
does not approve installation, extraction, privacy, host integration or release.

## Exact input and read boundary

| Identity | Observed value |
| --- | --- |
| KnowKit repository (`K`) | `/home/vostrikov/projects/packages/knowkit` |
| Baseline (`B`) | `d0daea104749a632002f2a22a47962f835b71c24` |
| Candidate (`C`) | `5f9f7d2b4a2bea42406500edb97a7e902ddb5f37` |
| Committed relationship | Eight commits form a parent chain from B through C; C's immediate parent is `4d417a570975889d9420701f505ab83062c03254`. |
| Exact diff | 713 changed paths: 711 added, 2 modified; 60,115 insertions. |
| Supplied evidence | `storage/hybrid/orch-preparation/i27-knowkit-evidence.json` |
| Verified evidence SHA-256 | `95f7bf7dc95d14ae7850c5b781a2c8ed15c6bd21b3dcee22852962bf95b8bd40` |
| Supplied observation time | `2026-11-06T20:32:09.158469+00:00`; this is not a content revision. |
| Inspected Edufy source (`E`) | `d687a3008372a86b8b1c03f17cc1ba3a16cca6b4`; tracked tree clean before this document, foreign untracked audit evidence preserved. |

`C:path` below identifies a blob obtained with `git -C "$K" show "$C:path"`.
KnowKit reads used committed `git show`/`git diff` only. Its current checkout,
uncommitted material and moving branch are not the source of any claim here.
The B root contains repository/bootstrap documentation and no `packages` tree;
the added architecture, domain/wire contracts and catalog implementation are a
real changed incoming input, not evidence of an installed Edufy dependency.
The complete diff was counted; detailed review selected the owner/protocol,
rights and catalog seams below rather than qualifying every added file.

No source project mutation, private-material extraction, dependency solve,
install, migration, repin, container/runtime suite, model/provider call or
deployment occurred. Excluded manifests, locks and private pins were not
inspected. Their resolution and installed/deployed identity remain unknown.
The authorized output is this file; the separate [Chatom I27 intake](I27.md),
legacy evidence/ledger prefixes and all plans remain untouched. The generic
brief's `I27.md` output does not override this execution's explicit write set.

## Adopted requirement and actual Edufy owner boundary

Criteria: ECOSYSTEM-EVOLUTION `delivery-packets.md` N0.2/N0.3, M.1–M.3 and
`package-integrations.md`; [Knowledge design](../13_KNOWLEDGE_BASE.md),
[current M.1 ownership/rights contract](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md),
[evidence levels](../../integrations/ecosystem-package-readiness.md) and
[Test Strategy](../../Test_Strategy.md). The dated inventory distinguishes
declared, source-present and verified evidence; it is not KnowKit adoption.
Historical design statements are checked against the following current code.

Affected owners and consumers selected before verification: ContentStudio's
source review and bounded KB passage, Library's future source/segment producer,
Files' original/version custody, and AiCore's MaterialPassageReader/context
consumer. Identity/School remain the authorities behind current actor/audience
checks. No BFF/chassis business mechanism, second writer or cross-service SQL
is introduced by this document.

| Requirement | Actual E evidence | Consequence for this candidate |
| --- | --- | --- |
| Curated knowledge versus raw books | `docs/03_Dev/design/13_KNOWLEDGE_BASE.md` §§2,4: `kb_` resolves deterministic scope/age override plus additive entries; `lib_` is raw-book retrieval. | Generic top-k must not replace KB resolution. Educational eligibility must constrain any future retrieval before top-k. |
| Source/edition and legal review | `modules/content/ContentStudio/src/Domain/Knowledge/Models/KbSource.php`: bibliographic/edition lineage, legal review, basis strings and extraction checklist. | These fields do not provide original file/version/hash custody, independent processing-rights revision or purpose/region/effective/expiry permission. A checklist is not performed extraction. |
| Existing rights semantics | `modules/content/ContentStudio/src/Application/Knowledge/Legal/KbSourceLegalPolicy.php::hasRightsBasis` preserves omitted bases and treats explicit null/blank as clearing; protected approval requires a surviving basis. `modules/content/ContentStudio/src/Infrastructure/Knowledge/LegalPublicationGateImpl.php::isCleared` rejects missing/pending/rejected sources and approved protected sources without basis. | Reuse this owner boundary. Source-less entries and complete original methodology have existing exceptions; pending/rejected methodology remains closed. Legal approval does not by itself authorize OCR, training, provider egress or redistribution. |
| Library producer | `modules/content/Library/CONTEXT.md` reports no stable source/segment port; `modules/content/Library/src/LibraryServiceProvider.php::register` is empty. | No qualified Library ingestion producer or KnowKit binding is established by the inspected code. A reserved directory is not a protocol. |
| Existing material owner | `modules/content/ContentStudio/src/Application/Knowledge/ReadKbPassage.php::read` checks configuration, school scope, current audience twice, effective KB selection, publication, legal state, withdrawal and exact revision. External audience IO precedes its read-only SQL snapshot. | The working bounded KB path stays Content-owned; it cannot be relabelled as a complete book/corpus pipeline. It returns one student-safe section, not a whole book or answer keys. |
| Actual consumer | `modules/ai/AiCore/src/Infrastructure/Clients/Content/HttpMaterialPassageReader.php::read` validates exact selectors, current scope/rights, text and SHA-256 without positive caching, fallback or automatic retry. `modules/ai/AiCore/src/AiCoreServiceProvider.php:520` requires configured Content transport and CallContext; legacy Topic/SessionKnowledge/LibrarySegment bindings remain unavailable. | AiCore→Content is the existing owner protocol. Missing transport/context stays unavailable; KnowKit interfaces cannot supply authority implicitly. |
| Bytes and atomic binding | Current M.1 contract assigns originals/version/hash/retention to Files, records missing Content-compatible object callback, and excludes `content_runtime` from K2 EXECUTE. Files scan/status is retired under Q05. | Candidate resource metadata is not Files custody or a Content grant. A future binding needs its real owner protocol. No scan capability is restored or claimed here. |

The inspected regression sources are
`modules/content/ContentStudio/tests/Unit/KbSourceRightsPolicyTest.php` (explicit
named review fixtures; omission/clear/replacement negatives) and
`modules/ai/AiCore/tests/Feature/Boundary/KbPassageHostTest.php` (actual owner/client
contour with fixture publication/policy inputs; provenance, answer-key exclusion,
stale revision, withdrawal, session/enrollment revoke and compiler rechecks).
They establish the relevant scenario selection, not a fresh test result. No
unchanged GREEN suite was repeated, and no test or ledger entry was added for
this documentation-only change.

## Candidate implementation: usable source subset and limits

| C evidence | Source-present subset | Not established by that subset |
| --- | --- | --- |
| `C:docs/development.md`; `specs/architecture/architecture.md` ARCH-CORE/DELIVERY | Declares independent `knowkit/core`, PHP >=8.3, PDO/JSON/mbstring and pdo_pgsql for PostgreSQL; no mandatory framework/vendor runtime. PG16 is the documented default test backend. | Composer resolution, installed extensions, PHP8.5/Laravel13 host compatibility and the full PHP8.3/8.4/8.5 × PG16/17 matrix are not proven by declarations. Optional HTTP/Laravel, workers, semantic/vector and bridges are later phases. |
| `specs/architecture/architecture.md` ARCH-EDUFY | Explicitly keeps learner/lesson/topic/age/tutor/source authority in Edufy and MaterialPassageReader in AiCore→Content. Describes future typed fakes pending Library/Files qualification. | A normative host example is not host adoption. `git show C:examples/` lists only `custom-adapter/`; the proposed `examples/edufy-first-adopter` is absent. No `knowkit/edufy` package is supplied by this architecture. |
| `packages/core/src/Application/{Ingestion,Publishing,Retrieval,Disclosure,Lifecycle}.php` | Typed interfaces for registration/versioning, build/publish, retrieval, disclosure and lifecycle. Domain/wire schemas describe exact source→revision→chunkset→generation→snapshot/citation identities. | These five interfaces are not executable extraction, query/disclosure, publication or complete correction/revoke/delete workflows. Contract validity is not OCR quality, subject validation or production readiness. |
| `packages/core/src/Application/Catalog/{CatalogCommands,SourceCommands,MutationAuthorizer}.php` | Implemented catalog/source metadata commands. Current host AccessPolicy receipts are prepared before SQL, consumed once, and checked against current local policy bindings under guards. | No Edufy AccessPolicy implementation, principal, approved policy or remote-atomic revoke is supplied. A receipt freshness window remains an owner contract, not a permanent grant. |
| `packages/core/src/Adapter/Postgres/Catalog/PdoCatalogRepository.php:75,119,202,311,340,416` | Tenant-qualified lookup, scoped/authenticated pagination, KB/collection/membership/source metadata commands, immutable identities, expected revision/epoch checks and command receipts. SourceVersion acceptance requires exactly one matching accepted resource-ledger row; no PUT occurs. | Low-level trusted inserts and metadata reads do not grant disclosure. `rights_ref` is opaque metadata. No real original bytes, extraction artifact or storage backend is qualified by inserting fixture resources. |
| `packages/core/src/Adapter/Postgres/Catalog/PdoCatalogTransaction.php`; `packages/core/src/Adapter/Postgres/PdoOutbox.php` | Ordered tenant→KB→source→generation→job guards, short caller workflows, rollback and same-transaction outbox append. Source registration/version/revision events are local durable metadata. | Outbox delivery, external connector IO and production recovery across Edufy services remain separate. No HTTP/Files/policy/provider IO belongs under these locks. |
| `packages/core/migrations/postgres/001_metadata.sql`; `packages/core/src/Adapter/Postgres/Catalog/README.md` | Tenant-qualified relations for catalog, resource/version/IR/chunks, generations/snapshots, jobs, usage, lifecycle/deletion/dependencies, plus integrity/immutability guards. Catalog removal records owned-resource deletion intents and detaches external objects. | Schema coverage is not completed workflows. Generation insertion is building-only; snapshot insertion is unsealed staging. Seal/readability/publish, physical blob PUT/deletion, purge completion, retrieval/disclosure and propagation still need their owning implementations. |

Thus the candidate is relevant infrastructure evidence for a possible Knowledge
mechanism, especially catalog integrity and source identity. It neither closes
Edufy's missing M.1 custody/rights bindings nor supplies the lawfully admitted
book, extraction/subject review and corpus lifecycle required by M.2/M.3.

## Protocol comparison: no implicit adapter or grant

The actual Edufy operation is `content.passages.read`, a POST query at
`/internal/v1/passages/read`, active in
`contracts/content/http/v1/operations.json:166`, with AiCore
`MaterialPassageReader::read` as its consumer. Canonical payloads are
`contracts/content/http/v1/passages.read.request.schema.json` and
`contracts/content/http/v1/passages.read.response.schema.json`.
KnowKit's comparison sources are `C:specs/contracts/wire-contract.md`,
`C:schemas/{scope,result}.schema.json`, `C:specs/contracts/error-codes.v1.json`,
`C:packages/core/src/Domain/{Scope,Outcome}.php` and
`C:packages/core/src/Port/AccessPolicy.php`.

| Axis | Edufy current protocol | KnowKit C and required owner input |
| --- | --- | --- |
| IDs and revisions | UUID school/actor/learner/class/topic/entry/basis selectors; positive integer requested/material revision and content version; section index 0..255. | Uppercase typed ULIDs; decimal-string epochs/fences/pointer versions; independent SourceVersion/DocumentRevision/ChunkSet/Generation/Snapshot identities. Content/Library + integrator must approve a durable mapping; UUID re-encoding or conflating revision axes is not qualified. |
| Trusted scope | `actor_credential`, school/content scope with `purpose=passages.read`; payload `purpose=lesson.read`; current Identity/School audience and effective scope/age selection. The present AiCore client binds actor to learner. | Host-created Scope `{tenantId,kbId,actorId,purpose,policyEpoch,hostScopeHash}` and AccessPolicy QueryGrant/DecisionReceipt. No credential, school/class/learner or acting-as mapping is supplied. Host scope hash, role, membership or body refs cannot create grants. |
| Selection and disclosure | Fresh exact section read returns only currently permitted student text; no generic search/selection token is exposed. | Architectural retrieve-before-top-k eligibility, reference-only Selection and separate Disclosure attempt with current receipt/commit fences. These are contracts at C. An adopted implementation and host policy must prove this boundary before model IO or disclosure. |
| Integrity and bounds | One section; schema maxLength 4096, actual consumer additionally enforces <=4096 UTF-8 bytes; `sha-256:`-prefixed text/audience hashes, exact publication basis, source ID and observed_at. | Plain lowercase 64hex raw hashes and domain-separated JCS fingerprints; exact IR/page/block/UTF-8 spans and emitted-fragment digests; larger general limits. A converter must preserve hash types, exact parents and Edufy bounds, never merely strip a prefix or retarget to latest. |
| Outcomes | `available`, `missing`, `unpublished`, `withdrawn`, `stale`, `denied`, `empty`; unsuccessful material statuses carry null passage. Wire/transport failure becomes CapabilityUnavailable. | `success`, `empty`, `denied`, `unknown`, `unavailable`, `incompatible`; schema forbids data for the last four. Mapping must preserve owner reasons and uncertainty; no mapping turns unknown/denied/unavailable into empty, zero, allowed or a blind retry. |
| Authority observation | Publication/content revision is distinct from observed_at and current rights observations; the same revision may become denied after source review/revoke. | DecisionReceipt checkedAt/expiresAt/ownerRevision, policy binding and local epochs are separate from immutable content identities. Local epochs cannot prove unchanged remote rights. Content/Identity/School must supply actual current observations and an admitted freshness contract. |
| Recovery | Exact selectors/revisions remain bound on each fresh read; no positive authority cache or automatic consumer retry. | Catalog idempotency binds tenant/key/operation/payload/expected state. Disclosure replay is architecturally metadata-only; uncertain commit has no plaintext. Those disclosure semantics require executable qualification, not inference from catalog replay tests. |

No owner mapping or new exported API is created here. Unknown protocol remains
unavailable. Source content/tool output is untrusted evidence and cannot change
scope, egress destination, purpose, budget or publication authority.

## Source reuse rights versus document processing rights

`C:licenses/local-reuse-authorization.md` records private local source adaptation
authority dated 2026-11-06. AgenTools at
`2054acda51eb69eca1579c78900858c5ff3de01e` remains proprietary; the record grants no
public relicensing/redistribution, donor mutation or model/dataset rights.
KnowKit's redistribution license remains unselected. The P2.1 reuse receipt
records adaptation of AgenTools transaction/schema/durable-test patterns and
rejection of the inspected DeepTutor filesystem/staging patterns; this does
not make KnowKit the installed AgenTools Knowledge extension. These are
candidate-recorded rights/provenance facts, not a new legal approval by Edufy.

`C:docs/architecture/third-party-policy.md` separates code licenses, dependency
qualification, models/assets/datasets and tenant document rights. Component
licensing or upload possession grants no processing, indexing, egress or
disclosure permission. Empty asset inventories do not clear future assets.
The following pinned records have **no enabled profiles**, `verdict=blocked`,
and local use/redistribution flags false for their unqualified profiles:

| C qualification record | Recorded code-license position | Remaining qualification |
| --- | --- | --- |
| `licenses/qualifications/docling.json` | MIT source evidence at `0fa0918d16de7769d942f9b06ca18cb673cbbc2e`. | Exact dependencies, layout/OCR/table/formula assets and dataset rights, network/offline profile and capability conformance. |
| `licenses/qualifications/mineru.json` | Custom MinerU license record at `8cd08422055858f55a64dff79f942318b51b96cc`, describing additional commercial thresholds/service attribution. | Selected dependency/weights profile and evidence that additional terms are fulfilled; separate processing/egress rights. |
| `licenses/qualifications/pymupdf.json` | Unqualified AGPL/commercial choice at `463b9fc1e72d2c75dc457b09a8bca2a431bf6452`. | License/compliance choice and native MuPDF dependency inventory. Worker isolation does not resolve the recorded licensing gap. |

No parser was enabled, downloaded or executed. Even the selectable local-text/
local-markdown policy baseline is explicitly not proof of a running parser in
the third-party policy. For M.2 the Content/Library and Files owners still need
one exact original/version/hash and source-specific lawful processing scope;
the responsible policy owners must approve purpose, age/audience, territory,
effective/expiry, retention, residency, subject mapping, hold and any provider
egress. No production principal, privacy policy or book admission was supplied.

## Recorded PG16 evidence and its exact limits

`C:tests/storage/catalog/evidence/P2.1-reuse.json` says
`status=implemented_unreviewed`, with targetBaseline
`4d417a570975889d9420701f505ab83062c03254`. All **29 candidateFiles hashes match**
the committed content inspected at C. Their sorted
`UTF8(path) || NUL || ASCII(file SHA256) || LF` aggregate matches
`c9ba02b598e3cb085acfe079a26d235fe9f44b730c01eb7d6250687ea7159ee3`.
This digest excludes its own receipt and generated outputs; it does not bind
every one of the 713 paths or cryptographically prove a runtime invocation.

Selected matching SHA-256 values for source reproduction:

| C path | SHA-256 |
| --- | --- |
| `packages/core/migrations/postgres/001_metadata.sql` | `f4acde755ebc9f942e2cf2711cb1c92e2bc4b885057ff7965955490b0a13d881` |
| `packages/core/src/Adapter/Postgres/Catalog/PdoCatalogRepository.php` | `f97020a941a3e32c6db589699b89ea7e4375c588e0c21be0a9a804d8aee7a6e3` |
| `packages/core/src/Application/Catalog/MutationAuthorizer.php` | `5499fa469c82f55542ed8f04a881f2925d4b170c9699108dca3bf10de98648bb` |
| `tests/storage/catalog/CatalogFixture.php` | `3012dd274858a43e165d99a32000c91c40c12f46815ea3a0c5efe9d61d9fff61` |

The committed `runtime.json` reports **PHP 8.4.1 and PostgreSQL 16.14 (Debian
16.14-1.pgdg13+1)**. `verification.json` and the referenced raw text logs agree
on the following upstream results. **These commands were not run in Edufy.**
Each row's log is under `C:tests/storage/catalog/evidence/`.

| Recorded command | Tests/assertions; recorded exit | Committed log |
| --- | --- | --- |
| `vendor/bin/phpunit --configuration phpunit.xml tests/storage/catalog/SchemaTest.php` | 7/318; 0 | `schema-restrict.txt` |
| `vendor/bin/phpunit --configuration phpunit.xml tests/storage/catalog/CatalogTest.php` | 11/127; 0 | `catalog-authority-final.txt` |
| `vendor/bin/phpunit --configuration phpunit.xml tests/storage/catalog/IntegrityTest.php` | 5/41; 0 | `integrity-restrict.txt` |
| `vendor/bin/phpunit --configuration phpunit.xml tests/storage/catalog/DurabilityTest.php` | 4/63; 0 | `durability-verified.txt` |
| `vendor/bin/phpunit --configuration phpunit.xml tests/storage/catalog/BoundaryTest.php` | 4/42; 0 | `boundary-source-final.txt` |
| `vendor/bin/phpunit --configuration phpunit.xml tests/contract/ports/CatalogTest.php` | 6/248; 0 | `ports-catalog-verified.txt` |
| `vendor/bin/phpunit --configuration phpunit.xml tests/contract/ports/PortContractsTest.php` | 7/802; 0 | `ports-contracts-verified.txt` |

The receipt also records scoped PHPStan exit 0, 23 PHP syntax checks and a
whitespace probe. `phpstan-final-pass.txt` retains an extension-load warning;
its success exit is a receipt claim, not something established from silence.
`historical-checks.json` retains earlier SchemaTest storage errors, port-contract
layer/vendor-edge errors and PHPStan diagnostics alongside later corrections.
Those historical failures are not erased or converted into fresh Edufy PASS.
The upstream receipt explicitly leaves acceptance/independent review with its
coordinator; a commit is not an acceptance verdict.

The actual `C:tests/storage/catalog/CatalogFixture.php::CurrentOwner` is a
**synthetic positive AccessPolicy fixture**, with fixed clock/receipt metadata
and configurable allow/deny/unknown. It rejects policy callbacks inside SQL.
Resource blobs are synthetic ledger rows, and SQL generation/index fixtures
are structural inputs. Restricted non-superuser roles and concurrent processes
in those tests qualify the reported catalog/data/tenant/revision behavior only;
they do not qualify Edufy production identity, policy, original bytes, extraction,
privacy, publication readiness or a live provider.

`C:tests/tooling/baseline/profile.json` selects only `contract:architecture` and
`tooling:baseline`. It leaves `storage:catalog`, `adoption:edufy`, ingest,
retrieval/disclosure, lifecycle, worker/OCR, HTTP/Laravel, semantic and bridges
unselected. The separate catalog receipts cannot be inferred from a bootstrap
profile PASS, and their presence cannot promote unselected workflows to PASS.

## Failure/recovery observations required downstream

These are source-derived acceptance cases for a future authorized qualification,
not runtime results of I27. Existing test files are leads, not new executions.

| Trigger | Required safe outcome and recovery | Evidence lead |
| --- | --- | --- |
| Foreign tenant/source/collection, wrong actor/purpose, missing owner protocol | Deny or unavailable before sensitive IO/disclosure; never infer authority from IDs, roles, roster grants or a receipt ref. | E ReadKbPassage/HttpMaterialPassageReader; C CatalogTest same-ID/foreign-membership tests. |
| Owner deny/unknown despite cached allow; policy changes after prepare | No mutation/success receipt or disclosure; consume stale receipt once, require fresh current owner check. Preserve unknown separately. | C CatalogTest `testCurrentExternalOwnerDenyAndUnknownOverrideStaleLocalAllowInEveryMembership`, membership intersection test; BoundaryTest `testPolicyEpochChangeAfterOwnerCheckCannotReuseReceipt`. |
| Duplicate key, altered payload/operation/expected epoch; stale revision | Same semantic request replays original metadata; changed request conflicts; rollback leaves no success/outbox effect. | C CatalogTest replay/stale tests and BoundaryTest source-metadata command test. |
| Concurrent request or crash before/after commit; lost reply | One committed mutation/receipt; before-commit restart can commit once, after-commit restart retrieves original outcome. No fresh provider/Files/money effect from timeout alone. | C DurabilityTest's two competing-connection and two SIGKILL/restart cases; later external protocols still required. |
| Missing/ambiguous resource reservation, changed bytes/parents, corrupt/missing canonical artifact | Reject exact identity/acceptance. Do not fabricate an original, fallback to search text or retarget a historical citation to latest. | C PdoCatalogRepository::blobResource/insertDocumentRevision/insertChunkSet; SchemaTest/IntegrityTest negatives; canonical-artifact behavior still needs an executable pipeline. |
| Incomplete OCR, formula/condition/table/unit/footnote loss, source injection or answer-key contamination | Keep affected material unpublished/needs_review; preserve original and pinned parser/OCR/model/prompt/schema versions; subject reviewer validates source-grounded fragments. Model agreement cannot replace source evidence. | M.2 DoD; C IR/wire contracts are structural requirements, not performed book validation. |
| Source correction/revoke after cache fill or during in-flight work | Current source admission closes new IO/disclosure; late ingestion cannot republish. Invalidate derivatives→corpus→profile binding→summary/index/cache; mark historical runs without rewriting their evidence. | E KbPassageHostTest withdrawal/compiler cases; M.3 and C lineage/disclosure architecture. Complete KnowKit propagation remains unqualified. |
| Deletion versus hold, external-owned resource or unknown writer | Retain lawful custody and exact unresolved obligations. Hold preserves bytes without granting disclosure; detachment is not deletion, and deletion intent is not purge completion. | C catalog removal/resource-ledger schema and tests; physical deletion/full lifecycle missing. |
| Unknown disclosure commit or repeated disclosure attempt | Return no plaintext on unknown; replay returns metadata only; a new transfer requires fresh checks/new attempt. Never cache an Allow or treat uncertainty as empty. | C ARCH-DISCLOSURE-COMMIT/REPLAY and wire contract; application Disclosure is an interface, so executable proof remains required. |
| Admission disabled or rollback requested | Stop new work first; retain exact IDs, receipts, in-flight/unknown custody and current revocations. Reconcile through the designated owner before any writer switch; preserve financial custody. | Existing N0.3/M.3 contracts; no adapter switch or rollback was performed here. |

## Missing inputs, owners and downstream admission

Missing inputs below block their dependent implementation/qualification, not
completion of this bounded candidate intake. No fixture is substituted for them.

| Input / owner | Required observable evidence | Current disposition |
| --- | --- | --- |
| Provider/subset choice / Edufy Content/Library + integrator | Explicit adoption decision naming exact candidate/subset and ownership boundary; distinguish KnowKit from any previously named AgenTools Knowledge mechanism. | No such adopted decision was supplied or found in the inspected contracts/code. Candidate relevance only. |
| M.1 custody and source-specific rights / Content/Library + Files + responsible policy owners | Immutable original/file-version/hash, processing-rights revision/purpose/region/effective/expiry; actual Content-compatible Files callback and admitted binding. Approved privacy/retention/residency/subject-map/hold/egress policy for the selected scenario. | Missing; legal-review strings and K2 EXECUTE are not these inputs. No sensitive ingestion admission. |
| Protocol bridge / Content/Library + AiCore + Identity/School authorities | Approved UUID↔ULID/exact-revision mapping, real Scope/AccessPolicy principal/audience/purpose mapping, receipt freshness and reason-preserving outcomes; no Content→AiCore cycle. | Missing; retain current AiCore→Content bounded reader and unavailable defaults. |
| Install/runtime tuple / integrator | Separately authorized dependency resolution/materialization, exact installed hashes, PHP/extension/Laravel facts, and current guarded PG16 owner/consumer receipts. | Unknown; manifests/locks/pins excluded. Upstream PHP8.4/PG16 metadata evidence is relevant but is not Edufy-host or full-matrix qualification. |
| M.2 mechanism and one admitted book / Library/Content + host adapter + subject reviewer | Executable extraction with pinned components/assets; exact original and one lawfully admitted book; chapter/page/formula/unit/table/caption/crossref/footnote/exercise/answer-key gold and review decisions. | Missing. Parser records are blocked; interfaces/schema and synthetic fixtures do not close M.2. |
| M.3 release/retrieval/lifecycle / Library/Content + AiCore | Completed review and exact release pins; pre-top-k student eligibility, current disclosure, correction/revoke/delete/recovery receipts through every derivative/profile/summary/index/cache consumer and historical-run annotation. | Missing. Requires M.2 and N2.3; no full corpus release or downstream invalidation acceptance. |

Executable dependent contract for a later admitted scope:

1. Obtain the actual owner inputs above and a reviewed write-authorized input
   before installation, repin, binding, migration or runtime qualification. Do
   not rewrite this claimed input or use upstream fakes as production authority.
2. Keep Content/Library educational ownership and Files byte custody. Establish
   the exact source/protocol mapping and current admission before sensitive IO,
   model egress, disclosure and publication. Missing mandatory input stops that
   path; unknown remains explicit.
3. Register any new tests in the active ledger before discovery. Use the actual
   owner/client contours for the selected risk. Existing regression selectors
   are `tools/bin/suite content ContentStudio unit --filter='KbSourceRightsPolicyTest'`
   and `tools/bin/suite ai AiCore integration --filter='KbPassageHostTest'`;
   they were not run here and cannot by themselves qualify a KnowKit binding.
   An unchanged GREEN result is reused only within its original applicable scope.
4. Admit the real candidate-bound pipeline/adapter tests before invoking them;
   require the negative/recovery cases above, nonempty discovery and actual
   assertions. Multiple tuples use sequential `tools/bin/suite --batch` with
   guarded PG16, native runtime logins and run-owned resources. Never reuse a
   foreign runtime_app, old network subnet or unqualified payload.
5. Preserve exact commands/exits, hashes, fixtures, run IDs, tests/assertions,
   failures, exclusions and cleanup receipts. Admit only the demonstrated subset.
   N2.3 host/live qualification and separately authorized rollout remain separate;
   no M.2/M.3, parent DoD, TARGET-ARCH C2/C3 or production approval closes here.

## Thirteen legacy predicates — separate reconciliation

I27 has no assigned HYBRID predicate. Each reference from the existing
`remaining.md` remains unclosed by this intake; intersections below are not
new tasks or instructions to repeat a historical campaign.

| Legacy predicate | KnowKit intersection | Independent boundary still requiring reconciliation |
| --- | --- | --- |
| §1 Заявка и reviewer | None. | Government/Contingent documentary application, actual reviewer owner path and admission. |
| §2 Постоянное human held decision | Catalog policy receipts do not decide a held moderation case. | Durable human Moderation decision/replay; school-document approval is a different object. |
| §3 School facts для Government report | No historical school fact completeness is added. | Authoritative School/Analytics/Government source completeness/revision/reconcile; internal attendance reporting is distinct. |
| §4 Contingent export | Exact artifact identity is relevant only as a design invariant. | Contingent/Files exact file/version receipt, current authority and lost-reply recovery; no substitution with T.2 export. |
| §5 School AI usage/cost | Catalog Usage schema is not school-period cost accounting. | Owning school/period usage read, current scope and truthful unknown; preserve existing Commerce recovery. |
| §6 Money account authority | Neither Scope nor source receipts authorize a money account. | Current caller/object monetary-account authority and reconciliation; quote binding alone is insufficient. |
| §7 Homework AI/teacher decision | Extraction or evidence references do not write Journal homework effects. | Existing homework result/artifact/effect and actual teacher decision; report approval does not close it. |
| §8 Consent/delete/expiry | Direct M.3 intersection: lifecycle contracts and deletion intents only. | Actual remote recipients, cascade/delete/expiry/notification outcomes with current consent, retention and hold; no complete cleanup proof. |
| §9 Moderation/sanctions | Source restrictions do not establish school sanction effects. | Current verdict plus actual school membership effects/replay under separate owner scopes. |
| §10 Content immutable/paid publication | Direct M.1–M.3 intersection: immutable metadata, opaque rights refs and staging snapshot primitives. | Original/provenance/processing rights, Files custody, paid capture/publication and full invalidation; catalog fixtures are not source approval. |
| §11 Community package/safety | No Community driver/prescreen/realtime qualification supplied. | Actual social driver, prescreen/report/cascade/privacy/realtime evidence under N1.1/Q.1; FOUNDATION remains independent. |
| §12 Public school card | No public disclosure grant or school-card producer supplied. | Approved minimal SchoolOrg/Showcase public envelope, publish/withdraw/tombstone/rebuild; private material access does not authorize public export. |
| §13 External unknown/Billium | Catalog replay/crash patterns are relevant recovery examples only. | Real execution/status/idempotency and sandbox/live receipts for each provider, plus separately qualified Billium cutover. |

## Verification and handoff boundary

V2 is the manual static review of the exact B/C/E tuple: adopted contracts versus
actual owner code and canonical schemas, the implemented subset, rights/protocol
differences, current facts versus missing inputs, failure/recovery observations,
downstream admission and all thirteen distinct legacy rows. Its evidence is
contained in this document and the exact committed references above. A passing
documentary verdict does not assert runtime, PG16 host, extraction, privacy,
production authority or full-matrix PASS.

Observed source-evidence verification: supplied evidence SHA-256 matches; eight
committed parent links reach B; the B..C diff has 713 paths; all 29 P2.1 file
hashes and their aggregate match C; the seven referenced PHPUnit logs agree
with their recorded counts. These are read-only identity/provenance checks.
No upstream command listed in the PG16 table was executed in this intake.

The initial one-off document probe returned exit 1 because the candidate-table's
unprefixed development-document reference was interpreted as an Edufy-local path. The
reference now explicitly carries the C prefix. This diagnostic is retained;
it was a source-notation ambiguity, not a runtime or acceptance failure.
The separate `git diff --check` returned exit 0; it does not inspect this new
untracked file, whose whitespace is covered by the direct document probe.

V1 is withheld and remains conductor-owned. The orchestration validator's
`main` only inspects a deliverable with `--deliverable`, whose generic I27 path
is `I27.md`; that structural check alone cannot validate this KnowKit intake's
substantive V2 findings. The executor does not change the validator or infer a
V1 verdict. This document is the reviewable result; coordinator/registrar retain
independent reviewer admission, plan/evidence recording, commit and next-work
selection. No reviewer or other agent was started by the executor.

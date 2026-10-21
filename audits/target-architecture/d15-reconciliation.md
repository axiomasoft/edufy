# D15 reconciliation with owner-approved D20

This correction preserves the original round-1 F2 finding as valid under literal D15.
Owner-approved PLAN2.D20 changes the predicate only for the eight identities in
`architecture/manifests/unavailable-capabilities.json`. No operations, events, authority contracts,
runtime policies or live refusal adapters are introduced or changed.

## Exhaustive adapter accounting

The supplied inventory was verified against HEAD operation metadata and every production
`modules/*/*/src/Infrastructure/Unavailable/*.php` file, including adapters without a throw.
Originally: **162 files = 144 operation-backed + 18 orphans**.
After reconciliation: **156 files = 148 operation-backed + 8 D20 refusals**, zero unaccounted files.

| Original orphan (fully qualified class) | Disposition |
| --- | --- |
| `AiCore\Infrastructure\Unavailable\CommerceEntitlementPort` | Restore metadata on `commerce.entitlements.check`, `EntitlementPort::isAgentEnabled`. |
| `AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable` | Restore `CommerceReservations` metadata on the five existing `commerce.reservations.{capture,release,renew,reserve,status}` operations. |
| `AiCore\Infrastructure\Unavailable\ContentLibrarySegmentUnavailable` | D20, `LibrarySegmentPort::resolveForTopic`, owner content. |
| `AiCore\Infrastructure\Unavailable\ContentSessionKnowledgeUnavailable` | D20, `SessionKnowledgePort::forTopic`, owner content. |
| `AiCore\Infrastructure\Unavailable\ContentTopicResolutionUnavailable` | D20, `TopicResolutionPort::{resolveByKey,resolveById}`, owner content. |
| `Analytics\Infrastructure\Unavailable\PlatformTombstoneRetention` | D20, `TombstoneRetention::purge`, owner platform. |
| `Government\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory` | Delete unused stub; the provider and operation metadata already use `Infrastructure\Clients\Platform\HttpLifecycleSchoolDirectory`. |
| `Identity\Infrastructure\Unavailable\AzGuardAuthorizationEngine` | Delete unused stub; the provider already binds `Infrastructure\Authorization\AzGuardAuthorizationEngine`. |
| `Marketplace\Infrastructure\Unavailable\LearningCourseReader` | D20, `CourseReader::hasPublishableCourse`, inherited from local `CourseCompleteness`, owner learning. |
| `Messenger\Infrastructure\Unavailable\PlatformTombstoneRetention` | D20, `TombstoneRetention::purge`, owner platform. |
| `Platform\Infrastructure\Unavailable\UnavailableAccountRetentionClock` | Delete unused deprecated delegate; provider already binds `LocalAccountRetentionClock`. |
| `Platform\Infrastructure\Unavailable\UnavailableLifecycleSchoolDirectory` | Delete unused deprecated delegate; provider already binds `LocalLifecycleSchoolDirectory`. |
| `Showcase\Infrastructure\Unavailable\PlatformTombstoneRetention` | D20, `TombstoneRetention::purge`, owner platform. |
| `Social\Infrastructure\Unavailable\PlatformTombstoneRetention` | D20, `TombstoneRetention::purge`, owner platform. |
| `Tutoring\Infrastructure\Unavailable\AiTutorSessions` | Delete dead adapter, `Application\Ports\Ai\TutorSessions`, provider binding/imports and Ai dataset case. |
| `Tutoring\Infrastructure\Unavailable\CommerceEntitlementReader` | Restore `EntitlementReader::isEntitled` metadata on existing `commerce.entitlements.check`; retain test case. |
| `Tutoring\Infrastructure\Unavailable\ContentLibraryReader` | Delete dead adapter, `Application\Ports\Content\LibraryReader`, provider binding/imports and Content dataset case. |
| `Tutoring\Infrastructure\Unavailable\IdentityAccountReader` | Restore `AccountReader::exists` metadata on existing `identity.account_reader.exists`; retain test case. |

## Deletion proof and exact test baseline difference

Repository searches covered both full names and short names (`TutorSessions`, `LibraryReader`, adapter names),
so imported aliases and string references also expose their original identity. The searches included apps,
modules, packages, tools, CI, Docker, contracts and current manifests/generated views, excluding vendors,
runtime storage and historical archive/ledger/plan documents. Before deletion, Tutoring Ai/Content names occurred
only in their own interfaces/adapters, provider imports/binds and the matching test imports/dataset rows.
No application caller, external consumer, alias registration or contract metadata used either placeholder.
The four other deleted classes had no consumers beyond their own declarations; existing providers bind the
implementations named above. Government reviewer runtime, fixtures, assertions and TTL were untouched.

`ForeignPortsUnavailableTest` had four dataset cases and now has **exactly two**: Identity and Commerce.
Only Ai/Content rows, their imports and the Ai-only argument branch were removed. Remaining cases preserve
the real container assertion, exact refusal metadata, SQL `beforeExecuting` failure guard, empty-query assertion,
HTTP fake/stray-request guard and `Http::assertNothingSent()`.

The historical baseline records Tutoring application and integration discovery as six tests each
(two discovery tests plus four foreign-port cases). The precise authorized difference is minus two per
equivalent discovery: **6 -> 4**, with foreign-port cases **4 -> 2**. The historical baseline/results are
unchanged; the permanent test ledger gets an explicit note. No skeleton or empty-discovery waiver is added.

## Enforced checks

`contracts check` retains operation consumer service/module, PSR-4 interface, declared method and adapter-file
checks, and client-call declaration checks. Every Unavailable file must be accounted for regardless of throw
syntax. D20 records are an exact eight-element set frozen by schema, including class, port, methods, owner,
consumer, provider binding and original refusal metadata. Missing, duplicate, unknown, altered, stale and
operation-overlapping records fail. Actual source is parsed without executing it; inherited interface methods,
concrete implementation, reachable provider registration and refusal-only method bodies are checked.
File-scope execution and executable parameter defaults cannot precede the refusal.

The new regression uses real provider `register()` calls and production adapters, SQL and HTTP attempt guards,
and all nine methods of the eight adapters. Source mutations test successful availability and foreign SQL/HTTP
for each method, plus file-scope IO, stale files, interfaces, bindings, overlap and registry corruption.
Gate and CI invoke the same regression. Pending records remain unimplemented capabilities.

The optimized shared workspace snapshot retains its seed/case isolation and now includes the D20 registry;
the schema is included through the existing schema directory copy. Its regression mutates/removes both inputs
and checks the complete source, seed and next-case inventory. The contracts-negative seed also includes both
inputs, providers and Marketplace's inherited interface. All prior negative scenarios are retained; orphan
diagnostics now require failure, with additional fully qualified/alternate/no-throw orphan cases.

F9 is consistent across check/export: omitted `ports` means `[]`, explicit null or a non-list fails.
Exporter regressions verify byte-identical empty consumers and failure before generated writes.
CLI usage advertises export, and README descriptions reflect strict D15+D20.

Wave-A archive moves and current TableOwnership data-source replacement were already present before this
correction. The archive README now describes D20. No archival JSON or TableOwnership exemption/baseline changed.
No active tool/CI/Docker/package/module reference to an archived source path was found by the prescribed rg search.

## Focused execution evidence

The executor runs focused tests only; conductor-owned V1–V7 and the full gate are intentionally not repeated.
Logs are kept outside product files under `/tmp/edufy-p22/`.

| Command or procedure | Result | Output |
| --- | --- | --- |
| tools container: `php tools/tests/unavailable-capabilities.php --only=refusals` | exit 0, 18 PASS, eight real bindings and nine refusal methods | `/tmp/edufy-p22/refusals.log` |
| tools container: `php tools/tests/unavailable-capabilities.php --only=registry` | exit 0, 98 PASS after file-scope IO regression | `/tmp/edufy-p22/registry-final.log` |
| tools container: `php tools/tests/contracts-export.php` | exit 0, 1003 PASS | `/tmp/edufy-p22/export-regression.log` |
| `bash tools/tests/workspace-copy.sh` | exit 0, 9 PASS | `/tmp/edufy-p22/workspace-copy.log` |
| tools container: `php tools/bin/contracts export --write` | exit 0; 14 OpenAPI, 10 AsyncAPI, zero errors | `/tmp/edufy-p22/export-write.log` |
| Existing workspace generator functions, calculate all outputs, reject drift outside write set, write changed generated paths only | exit 0; dependencies plus AiCore/Tutoring cards | shell output |
| tools container: Pint on the six changed PHP files | exit 0; two files formatted | `/tmp/edufy-p22/pint.log` |
| tools container: PHP lint on six changed files; Bash syntax on four changed scripts | exit 0 | `/tmp/edufy-p22/syntax.log` |
| canonical tools test runner: `test module Tutoring --suite integration --filter=ForeignPortsUnavailableTest` with `TEST_RUN_ID=p22_tutoring_focused`, UID/GID 0 and project `edufy-p22-tutoring` | exit 0; exactly 2 tests, 14 assertions, zero failures/errors/skips, one pre-existing deferred obligation | `/tmp/edufy-p22/tutoring.log` |
| `git diff --check`; JSON comparison against HEAD after excluding only operation `ports` | exit 0; no whitespace problems or other operation changes | shell output |

The filtered Tutoring test used the existing vendor mirror synchronized through `vendor-sync.php`, with
`composer dump-autoload` only after deleted files; no dependency installation. The canonical runner provisioned
only its disposable `_test` database. Its Compose project was removed with `down -v --remove-orphans` at exit
(`/tmp/edufy-p22/tutoring-cleanup.log`). No Government reviewer suite ran.

No commit, plan mutation or lifecycle command was performed by the executor.

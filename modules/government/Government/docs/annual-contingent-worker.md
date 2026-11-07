# Annual contingent worker

From `apps/government`, use the Government runtime LOGIN and existing owner wire
credentials. Trusted local admission is
`php artisan government:annual-contingent:dispatch <requestKey> <YYYY-MM-DD>`.
It commits a pending intent and prints its ID without contacting School or Platform.
The same key/date returns the same intent, including after completion; a conflicting
key fails. Annual keys have their own persisted unique column, so daily and annual
requests with the same caller key and date cannot steal each other’s intent.
No accepted annual filing schedule exists in the owner runtime. The date remains
an explicit trusted local input; no official date or public report endpoint is added.

Supervise `php artisan government:annual-contingent:work` separately (development
compose: `svc-government-annual-worker`). `--once` advances at most one school.
Polling discovers committed intents directly; a dead dispatcher loses no admission.
Distinct requests remain pending behind the current annual generation. Daily work
uses a different kind/claim lock and its existing publication protocol is unchanged.

On first claim, capture the applicable Government jurisdiction history for the
requested date in one local read, then persist sorted school IDs and their ministry
mapping under the generation fence. This scope covers only schools in Government's
local dated jurisdiction, not a global School roster. Platform lifecycle
acknowledgements neither establish nor alter this membership. The authority epoch/cursor
is saved with it; a later authority mutation blocks this generation until a separately
qualified reconciliation is available. Restart retains the saved membership. Even an
empty local scope requires a complete source/roster/authority witness. A legacy checkpoint
without intact membership fails closed and retains custody for owner resolution.

The internal `AnnualReportSource` port must supply a sealed complete source manifest,
an immutable annual bundle including GIA, a matching reconciliation receipt and current
processing/retention/pin/coverage status. All source IO precedes local SQL write locks.
Production binds `UnavailableAnnualReportSource`: real M4/M5/M6/M8 inputs and the School
source session protocol are still absent. Local Government J and School invalidation
markers never supply this proof. No wire operation, production capability or policy is
invented by this port; only explicit test fixtures implement the positive path.

The worker saves the manifest, stages at most one school's private bundle per step,
then checks exact staged membership and the ordered output root against the full
manifest and receipt. Only after reconciliation do bounded steps insert immutable
official rows and publication membership. Each output/checkpoint commits together under
the live building token and current local J fence, with an expiry recheck after writes.
Each step yields its 60-second database lease; a killed step resumes after expiry
with a new token. Stale membership, result, checkpoint, error and finalize writes
cannot change a successor. A killed process resumes its saved manifest, staging and
phase without replacing the source session/cut. Lost reconciliation replies retry the
same session/root; lost release replies retain a durable release obligation.

Official school/date snapshots keep their first immutable values and submission
time. A preexisting row can satisfy a new intent only when its identity, form, content
and proven source coverage match staged values; submission/observation times are not
content revisions. A conflicting row raises `official_basis_conflict`, retaining the
first row and previous head. There is no automatic amendment. Standalone `buildAnnual`
and unqualified `storePreparedAnnual` refuse official persistence; `prepareAnnual`
remains a nonpersisted diagnostic of the existing per-form inputs. Partial/missing/unknown sources do not insert an
official row or advance a checkpoint. An existing incomplete/unknown immutable row
or a changed captured jurisdiction blocks progress with an explicit error; it is
never rewritten, silently skipped or promoted to complete. The generation remains
retryable, and its token/error/membership remain custody. Automatic resolution of
such official history needs a separate owner decision.

The additive migration refuses rollback while any annual intent exists, including
pending, and SQL preserves captured membership and completed generation metadata.
The additive annual head changes visibility as approved in D5: individual rows are
custody until the entire manifest is reconciled, official membership is exact, and
complete/head switch commit atomically with the base-head CAS and current J fence.
Readers/exporters select only members of the published head. Legacy rows receive no
fabricated head or proof. Published manifests/membership/staging and all official values
are immutable in SQL; used custody refuses downgrade. Exports and Files binding/download
callbacks additionally require current source status and current Government access;
unknown/revoked/unavailable status denies disclosure. Production therefore stays closed.
The legacy `handle(date)` admits
an idempotent `annual:<date>` intent and synchronously advances it through the same
bounded steps when it is next; its return counts advanced school checkpoints.
Production uses the separate dispatch and polling commands.

Process tests use actual production artisan entrypoints and `government_runtime`
SQL with explicit source IO fixtures. They do not certify real School historical
completeness. Full real-source HWM/catch-up/reconcile, actual source sessions, historical
coverage, authority/policy qualification and report truthfulness remain open parent
obligations. Synthetic manifests and receipts are explicitly marked synthetic and prove
only the Government publication mechanics. The stored
`high_water_mark` is admission metadata, not a claimed source cutoff.

The owner registers SELECT exemptions for `org_school_ministry_history` only from
`BuildAnnualContingentSnapshotJob::schoolSnapshot`, private `gov_annual_staging` only
from `output`, and `gov_annual_members` only from `finalize`. These permit complete
generation reconciliation in the trusted worker. Per-school staging/membership writes
and export reads use tenant-scoped Eloquent. Other tables, call sites and all raw writes
keep the tenant guard. This adds no cross-owner database access or user authority;
console admission stays inside the trusted Government runtime.

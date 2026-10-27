# P4.11 source completeness

## Historical gap

Inspection of the existing owner code found no authoritative reporting checkpoint
that can attest the historical replay in `fb2db549` as complete:

- Journal's `SchoolJournalAnalyticsEloquentReader` computes attendance from known
  `jrn_attendance` rows on the day and marks from known numeric `jrn_marks` rows
  created that day. Neither query has a source closure, expected attendance census,
  verified import baseline or change frontier. Finalizing a student's statement
  does not close every school's daily attendance and mark inputs.
- Contingent's school/class enrollment intervals and dated employment support
  known historical counts, but have no verified opening census or authoritative
  change frontier for the requested reporting interval. Undated staff does not
  establish historical employment. Current staff attributes also do not prove
  their historical values for `report_counts`.
- SchoolOrg year/class rows describe the known structure, without an attested
  historical structure/grade census covering the daily or contingent interval.
- Analytics projection timestamps and `jrn_school_fact_publications` prove
  computation/publication progress, not source completeness.

Consequently there is no supported way to turn the old replay's daily or
contingent envelopes into complete facts. No historical coverage is fabricated,
and no historical backfill, production write, subscription or cutover is run.
This is an implementation inspection, not a census of a production database.

## Additive owner observations

The new source-owned `jrn_reporting_source_observations` and
`idt_reporting_source_observations` retain exact school, inclusive interval,
versioned input fingerprint, per-family row counts, observation time and named
coverage gaps. Only hashes/counts are persisted, without student/staff payloads.
Repeated identical inputs reuse their observation; input corrections and different
schools/intervals produce different fingerprints. A fingerprint is an observation
of queried local inputs, not a transaction-wide source frontier or completion proof.

Collection is explicit through `analytics:school-fact-sources-observe`:

```text
--school=<uuid> --source=journal --from=<day> --to=<same-day>
--school=<uuid> --source=contingent --from=<start> --to=<end>
```

Journal is limited to one day; Contingent to 366 inclusive days. Each family is
limited to `--row-limit=1..10000` (default 10000). An overflowing family refuses the
operation before persistence, rather than checkpointing a truncated scan. Empty
inputs remain partial. These observations can be collected for future periods,
but do not establish a baseline or close those periods. Database constraints
prevent promotion of observation rows to complete. Populated rollback refuses
data loss. There is no automatic collection, publication, projection rebuild or
remote IO; ordinary fact reads remain read-only.

## Government selection

The optional additive wire metadata `source_coverage` carries source attestations.
For `daily_dashboard`, selection requires Journal, Contingent and SchoolOrg. For
`contingent_counts`, selection requires Contingent and SchoolOrg. Every required
proof must declare complete coverage for exactly the requested school and interval,
identify a source revision and bind the envelope's facts revision. The envelope
itself must be complete and have known freshness/generation. Existing suppression
requirements still apply. Missing, partial, wrong-school, wrong-period and
wrong-revision proofs retain the legacy adapter. Unproven complete labels also
leave Government's prepared backfill checkpoint pending.

Source attestations are assertions authenticated by the existing School boundary;
Government checks their binding, not a remote source's database or a cryptographic
signature per proof. The new observation collectors cannot issue complete proofs.
The real School feed continues to emit partial/missing daily and contingent facts;
complete attestations in tests are explicit synthetic protocol fixtures only.
`academic_year` and `report_counts` do not require the new source proof map;
envelope identity and known freshness are checked for every form. The real
report-count feed remains partial.

Before real complete envelopes can be emitted, each owner must establish its
authoritative baseline/closure and change frontier, include SchoolOrg structure
coverage, bind the matching source revisions to the computed facts, and define
correction invalidation. Those are residual source obligations, not implicit
authorization to seed complete checkpoint rows. No production activation occurred.

## Verification

Only the new source checkpoint file and new/changed Government test methods are
selected. Their command output and runner receipts are retained alongside this
document. Existing unchanged receipts in the test ledger remain prior evidence;
neither full module suites nor the conductor's withheld V1 are run here.

The 19 distinct selected cases have passing evidence without repeating unchanged
passing cases:

| Receipt | Actual result and disposition |
| --- | --- |
| `government-coverage.json` | 12 selected new/changed Government cases passed. |
| `source-checkpoints.json` | Initial source run: 1 passed, 6 failed. The invalid interval/tenant case remains prior passing evidence. |
| `source-checkpoints-fix.json` | Only the 6 failures retried after disjoint scoped queries and explicit school fixtures: 4 passed, 2 fixture errors. These 4 include Contingent revisions, partial-only SQL enforcement, collection/no promotion, and migration rollback. |
| `journal-fixture-fix.json` | Only the 2 failures retried: missing Discipline FK in the new fixture identified; 2 errors retained. |
| `journal-references-fix.json` | Both remaining Journal correction/truncation cases passed after completing the fixture's real class/subject/discipline hierarchy. |
| `publication-assertion.json` | The single changed assertion passed after binding the no-publication check to `SchoolFactsPublisher::NAME`. |
| `freshness-assertions.json` | The single extended Government method passed with explicit null-freshness and generation-zero negative cases. |

The original red receipts are retained as evidence of repaired implementation and
fixture difficulties, not reported as passing runs. No broad rerun was used to
combine the incremental receipts. The tests exercised only marked disposable
databases; Government backfill calls above are synthetic test fixtures, with no
operational backfill execution. The Compose project used stable
`TEST_RUN_ID=p411complete908a7c69`; individual test IDs were passed through
`compose run -e TEST_RUN_ID=...`. All Docker commands used
`DOCKER_HOST=unix:///run/user/1000/docker.sock`, `EDUFY_TOOLS_UID=0` and
`EDUFY_TOOLS_GID=0`.

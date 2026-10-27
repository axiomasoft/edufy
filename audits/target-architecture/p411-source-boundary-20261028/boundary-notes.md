# Source observation owner boundary

Analytics now imports `Journal\Contracts\JournalSourceCheckpoints` and
`Contingent\Contracts\ContingentSourceCheckpoints`. Each owner binds its interface
to its existing collector in its own service provider. The collectors return
value arrays containing exactly the former CLI projection: `school_id`,
`period_from`, `period_to`, `source_revision`, `completeness`, `row_counts`, `gaps`.
Persistence models, identifiers and mutation methods stay inside their owners.

The projection moved directly from the command to the collector's existing
`firstOrCreate` result. Field order, revision inputs, bounded queries, validation,
partial-only constraints, idempotency and the command's tenant/transaction
boundary retain their existing behavior. No subscription, schedule, publication
or completeness promotion was added.

The production source-completeness additions in `5a55e1e3` were inspected,
including the Government coverage helper and its changed callers. The other
introduced foreign Domain imports were the SchoolOrg model references in the two
observation migrations. Both now use the existing `org_schools` table name,
matching neighboring migrations and preserving the same foreign keys. The
Government additions use their own module classes. Older foreign model imports
in `Analytics/Infrastructure/Government/GovernmentSchoolFactsReader.php` predate
that commit and were left outside this repair.

Persistence, truncation, invalid interval, tenant isolation, partial-only and
rollback assertions moved from Analytics into Journal and Contingent tests.
SchoolOrg model imports in owner tests are fixture construction only. Analytics
source-observation tests use the Journal and Contingent Contracts exclusively.
The new owner test files were registered as active `moved` ledger entries before
their first run.

The CLI regression replaces both owner bindings with interface-only test doubles,
asserts the handler's interface parameter types and checks exact JSON output,
tenant context, transaction context, forwarded limits, default source selection,
validation errors and owner error output. The previous concrete/model dependency
cannot satisfy this test. Owner contract tests reject model-shaped results and
assert the exact seven public keys and JSON value round trip.

## Verification

All test commands used `DOCKER_HOST=unix:///run/user/1000/docker.sock`,
`EDUFY_TOOLS_UID=0`, `EDUFY_TOOLS_GID=0`, and the stable
`TEST_RUN_ID=p411source1028boundary` with Compose project
`edufy-p411source1028boundary`. Existing local images were used with `--pull never`.
Only the exact changed source-observation case names were selected; no unrelated
Government cases or complete suites ran.

| Check | Result | Receipt |
| --- | --- | --- |
| Journal source observation, five exact cases | 5 passed, 30 assertions, exit 0 | `journal-result.json`, `journal.txt` |
| Contingent source observation, five exact cases | 5 passed, 27 assertions, exit 0 | `contingent-result.json`, `contingent.txt` |
| Analytics source observation CLI, four exact cases | 4 passed, 35 assertions, exit 0 | `analytics-result.json`, `analytics.txt` |
| Pint on the 12 changed PHP files | PASS, exit 0 | `style.txt` |
| `git diff --check` | exit 0 | `diff-check.txt` |
| Remove only this Compose project's database and network | exit 0 | `cleanup.txt` |

Two initial command invocations were rejected because Compose `run` does not
accept `--no-build`. Neither started a formatter or a test. Their diagnostics are
retained in `style-command-initial.txt` and `journal-command-initial.txt`; the
commands were corrected by omitting that flag. Every selected test then ran once
and passed. No install, image build, external provider CLI, production write,
commit, plan mutation or additional agent was used. The withheld V1 acceptance
remains with the coordinator by contract.

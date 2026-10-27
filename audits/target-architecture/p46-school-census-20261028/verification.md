# Scoped verification

Only the new SchoolOrg census test class ran. No full suites, acceptance V1,
provider CLIs, subagents, production mutations, commit or push ran. The
coordinator owns acceptance and commit. No lifecycle consumer was activated.

Every Compose invocation used:

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock
EDUFY_TOOLS_UID=0
EDUFY_TOOLS_GID=0
TEST_RUN_ID=p46census52b
COMPOSE_DISABLE_ENV_FILE=1
```

The project was always `edufy-p46census52b`, using
`docker/compose.tools.yaml`. The database was the runner-owned disposable
`edufy_p46census52b_test`. The exact active ledger entry and School owner fixture
manifest registration preceded the first run. The test runner synchronized the
School app's path-package vendor copies offline. Runtime assertions used the
actual `school_runtime` login; `fixture_admin` was used only for concurrent owner
writers and DDL availability tests. Project cleanup removed its PostgreSQL
container and network, leaving other projects untouched (`compose-cleanup.log`).

| Check | Result | Evidence |
| --- | --- | --- |
| First new-class run | Exit 1; 8 setup errors, 0 assertions | `census-tests-setup-red.json`, `.log` |
| New census core tests after setup correction | Exit 0; 8 tests, 143 assertions | `census-core-tests.json`, `.log` |
| Two subsequently added regression cases, exact-name filter | Exit 0; 2 tests, 9 assertions | `census-regression-tests.json`, `.log` |
| Contract export generation | Exit 0 | `contracts-export.json` |
| New request/response example validation in tools image, network disabled | Exit 0 | `contract-examples.log` |
| Scoped Pint, three new PHP files | Exit 0; PASS | `pint.log` |
| `git diff --check` | Exit 0 | `diff-check.log` |

The first run failed because the owner fixture migrates before Laravel rebuilds
tables, leaving PostgreSQL functions in place. The migration now uses CREATE OR
REPLACE FUNCTION, matching repeatable fixture setup. The red receipt/log are
retained. No passing core cases were repeated when the two regression cases were
added. Pint passed without changing PHP behavior.

The core test invocation (both attempts) was:

```sh
env DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p46census52b COMPOSE_DISABLE_ENV_FILE=1 docker compose -f docker/compose.tools.yaml -p edufy-p46census52b --profile db run --rm test module SchoolOrg --suite application --filter=TenantCensusWireTest --out=audits/target-architecture/p46-school-census-20261028/census-tests.json
```

The first and second output files/logs were renamed to their red/core evidence
names above. The only later test invocation was:

```sh
env DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p46census52b COMPOSE_DISABLE_ENV_FILE=1 docker compose -f docker/compose.tools.yaml -p edufy-p46census52b --profile db run --rm test module SchoolOrg --suite application '--filter=TenantCensusWireTest::test_(legacy_inventory_is_unchanged_with_census_authority_disabled|migration_roundtrip_rotates_generation_without_changing_owner_rows)$' --out=audits/target-architecture/p46-school-census-20261028/census-regression-tests.json
```

Coverage includes UUID pages, cumulative digest/count and omitted-tail detection,
inactive rows, final proof validation, first/continuation retries, insertions on
both sides of a cursor, seen/unseen deletions, state/ID changes, truncate,
uncommitted writer rollback/commit, a writer blocked during page certification,
empty and exact-limit completion, unavailable source/generation/signing key,
forgery/skipped-page and page-size refusal, authority and tenant restoration,
outer snapshot refusal, generation custody, legacy response compatibility and
migration reinstall invalidation.

The existing six green TenantDirectoryWireTest cases were not rerun. Their
unchanged passing receipt remains in the active ledger (filter
`TenantDirectoryWireTest`, receipt suffix `s181031267864.json`). A new regression
case proves the exact legacy response while census authority is disabled.

Contract export refreshed the School OpenAPI document. The general exporter
also surfaced unrelated existing AI OpenAPI and Moderation AsyncAPI drift; those
two generated changes were restored. Only the School generated document is part
of this change. The generated School operation references the new schemas and
has no consumer ports.

An additional host-side example check was refused by Composer: the host has PHP
8.3.35 and tools dependencies require >=8.4.1. Its output is retained in
`contract-examples-host-red.log`; validation then passed in the existing tools
image using `docker run --network none --user 0:0`. This is a resolved local
tooling limitation, not a pending check.

Introduced imports were inspected: only SchoolOrg classes and existing
Edufy/Illuminate chassis libraries are imported. There is no foreign module
Domain/Application/Infrastructure/Presentation import, cross-owner SQL, new
grant or consumer binding. The remaining provider/batch/ACK isolation gap is
documented in `protocol.md`; these component results do not establish P4.6
acceptance or permission to delete.

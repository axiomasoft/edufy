# Focused verification receipts

All commands used `DOCKER_HOST=unix:///run/user/1000/docker.sock`,
`EDUFY_TOOLS_UID=0`, `EDUFY_TOOLS_GID=0`, `COMPOSE_DISABLE_ENV_FILE=1`,
the stable project run ID `p46pi_af58430b` and Compose project
`edufy-p46pi-af58430b` with `docker/compose.tools.yaml --profile db`.
The run database was isolated PostgreSQL on tmpfs. No full/release suite,
acceptance V1, provider CLI, image build, snapshot or additional agent ran.

Fourteen distinct test methods have passing receipts across these focused runs.
There was no unchanged full-class repeat after a passing class run.

| Receipt | Filter / coverage | Result |
| --- | --- | --- |
| `owner-tests.json`, `owner-tests.txt` | New `PolicyDestructiveIntentsTest` class, initial implementation | Shell exit 1; tenant guard rejected raw access to the new school carrier. Replaced raw access with a `BelongsToTenant` model; no allowlist or exemption added. |
| `owner-tests-scoped-model.json`, `owner-tests-scoped-model.txt` | Same class after the carrier fix | Shell exit 1; five methods passed. Seven errors exposed a reused `first()` builder carrying LIMIT into completion UPDATE, plus an audit-setting fixture below its existing minimum. The builder is now cloned for the lookup and the fixture uses 3650 days. |
| `owner-tests-completion.json`, `owner-tests-completion.txt` | Exact eight affected/changed methods: retry, matching writes, floor/catalog/ancestry SQL, ambiguous responses, backend recovery, immutable custody, cross-school/invalid completion, capacity/overlap | Exit 0; 8 passed, 55 assertions. Includes the strengthened cross-school acquire identity-conflict case. |
| `owner-tests-custody.json`, `owner-tests-custody.txt` | Exact two newly added methods: NULL school binding and migration rollback custody | Exit 0; 2 passed, 5 assertions. |

The four unchanged methods retained as prior passing evidence from
`owner-tests-scoped-model.txt` are:

- `test_writer_waiting_inside_sql_statement_sees_the_committed_intent`
- `test_acquisition_refuses_an_in_flight_writer_then_resolves_its_committed_value`
- `test_stale_repeatable_read_and_serializable_writers_are_refused`
- `test_outer_transactions_and_external_ancestry_are_not_persistent_proofs`

The waiting-writer case starts an independent owner SQL process, proves it is
waiting on an advisory lock before the acquire transaction commits, and then
requires the direct UPDATE to refuse with SQLSTATE 55P03. The recovery case
terminates the real PostgreSQL backend, reconnects, advances application time
ten years and proves the same durable record still excludes policy writes.
Ambiguous acquire and completion responses are injected after real commits;
retries use the original operation identity and preserve its outcome.

P4.6 remains incomplete. See `protocol.md` for the tenant census, external
ancestry/data exclusion, provider fencing/recovery and receipt-verification gaps.
The coordinator owns independent acceptance, recording and commit.

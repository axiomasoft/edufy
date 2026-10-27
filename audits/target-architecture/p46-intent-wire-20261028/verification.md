# Scoped verification receipts

All runs used rootless `DOCKER_HOST=unix:///run/user/1000/docker.sock`,
`EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p46iw_f9efbb15` and Compose
project `edufy-p46iw-f9efbb15`, with the exact new test file registered in the
Platform application ledger before the first run.

1. Initial filter `PolicyIntentWireTest`: exit 1, 10 tests, 3 passed, 7 failed
   (1 assertion failure, 6 teardown errors), 110 assertions, 13.90 seconds.
   The initial console receipt showed these passing tests:
   - `test_malformed_wildcard_and_foreign_grants_cannot_create_or_read_custody`
   - `test_machine_scope_must_name_the_exact_school_owner_and_purpose`
   - `test_schema_rejects_spoofed_identity_and_caller_asserted_completion`
   Initial failures were fixed locally: compare replay objects independent of
   JSONB key order, and clear the disposable test owner's Wire receipt rows before
   migration rollback. The initial raw log was overwritten by the correction run;
   the console receipt remains in the executor session and is transcribed here.
2. `correction-tests.{json,txt}`: exact seven previously failing method names,
   exit 1, 6 passed, 1 failed, 55 assertions, 10.36 seconds. All fixture fixes
   passed. The remaining test expected 503 for a changed school but the retained
   Wire identity correctly rejected it with 409 before acquisition. Corrected
   that expectation only.
3. `scoped-tests.{json,txt}`: only
   `test_caller_school_policy_operation_and_digest_cannot_be_substituted`,
   exit 0, 1 passed, 12 assertions, 1.82 seconds.

Every new case has a passing receipt. No unchanged passing case was rerun.
Existing owner-local policy-intent receipts remain prior evidence; they were not
rerun. No full suite, withheld V1, snapshot, provider CLI or subagent was used.

`syntax.txt` records formatting and PHP syntax checks for the seven changed PHP
files. `contract-examples.txt` validates only the two new operations' request and
response examples using the real Wire catalog/schema validator in the tools
container. The host attempt (`contract-examples-host.txt`, exit 255) refused
Composer's PHP >=8.4.1 requirement on host PHP 8.3.35; the pinned container supplies
the supported runtime. This did not prevent the scoped database tests.

## Generated scope

The contract export and workspace manifest generators completed. Unrelated
pre-existing generated drift in AI, Moderation and other module cards/dependency
edges was discarded from this change; `generation.txt` records the full initial
generator output. The dependency graph retains only the two new Platform
operations. The Platform card also refreshes its count of existing owner test
files. Full global generation equality is not claimed.

The workspace generator hashes the entire service/module source set, so changing
`apps/platform/service.json` requires the same new source-set hash in all twelve
owner apps' `bootstrap/catalog/modules.json` slices and the generated module-map
view in `docs/03_Dev/design/19_MODULE_MAP.md`. Those thirteen generated files are
the only paths changed outside the declared include set. They contain no new
consumer wiring or grants.

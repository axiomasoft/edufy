# A5.1 — контракты, packages/wire, doubles, полная разметка связей
iteration: A5.1  base: e9de995244833d8f0ceeb0d67df0b21ba2a38c6a  head: см. status.json / git log  status: ready_for_review
previous: A4.2 ready_for_review (head e9de9952 записан в status.json). A2.5 gate по-прежнему отложен владельцем (DEVIATION).
paths: contracts/** (README, _shared, 14 owners http/v1 + events); packages/wire/**; tools/bin/contracts, tools/bin/lib/wire-autoload.php,
  tools/tests/contracts-negatives.sh; tools/bin/image, docker/app.Dockerfile; .github/workflows/tests.yml (job contracts);
  apps/*/service.json (provides/consumes), apps/*/composer.json+lock (edufy/wire pin); modules/school/SchoolOrg (composer.json,
  Clients/Government/HttpTerritoryReader + unit test); architecture/ledger/hybrid-progress.json (a5_1), test-migration.json (a5_1);
  docs/03_Dev/Test_Strategy.md, Service_Monorepo_Standard.md; plans grok/commands.md, iteration.md, results/A5.1.json, status.json, handoff.md
ledger: a5_1 total 5764 — removed 3794 (134 name_only), api 1641, K1 161, event 43, blocked 122, K2 3; ports contract 398 / blocked 67.
  A1 code-links/data-links не менялись. test ledger 0 violations.
checks:
  - `php tools/bin/contracts check` exit 0: 215 ops, 14 owners, 43 events, 5763 ledger links all marked (5764 incl. 1 client call), 557 consumer port ops, client_calls 1, errors 0
  - `TEST_RUN_ID=a51-1540 php tools/bin/contracts doubles` exit 0: 215 ops × 6 scenarios (success/reject/unavailable/timeout/stale/duplicate), 1582 HTTP calls via php -S, errors 0, ~2m20s
  - `bash tools/tests/contracts-negatives.sh` exit 0: 11/11
  - `packages/wire vendor/bin/phpunit` exit 0: 13 tests / 819 assertions
  - `php tools/bin/test module SchoolOrg --suite unit` exit 0: 7/7 passed (pilot HttpTerritoryReaderTest, also without DB)
  - `php tools/bin/test module SchoolOrg --suite application` exit 3: no-tests (4 deferred) — not counted as pass
  - `php tools/bin/test service school --suite boot / government --suite boot` exit 0: 3/3 and 3/3
  - `php tools/bin/test service school --suite component` exit 0: 6/6 (85 assertions)
  - `php tools/bin/workspace check; workspace manifest --check` exit 0: OK / OK
  - `tools/tests/workspace-negatives.sh` exit 0: 15/15
  - `php tools/bin/isolation school` exit 0: gate OK
  - `tools/tests/test-runner.sh` exit 0: 16/16
  - `tools/tests/module-independence.sh` exit 0: 42/42
  - `php tools/bin/test ledger` exit 0: 0 violations
  - `php -l (all new PHP) / pint on packages/wire` exit 0: clean (tools/bin/image pint findings pre-existing at HEAD)
not_run:
  - GitHub Actions job `contracts` (pushed only)
  - image rebuild with the contracts subset
  - db-clean-install (no new DB objects in A5.1)
  - module suites of apps other than school/government
  - producer handler for government.territories.read (C2.1) — pilot is consumer side over a ContractDouble
  - phpstan / composer-dependency-analyser on packages/wire
  - N−1 compatibility (A5.2)
blocked:
  - 122 ledger links blocked: AzGuard 0.6 inside identity 74 (B2.1), callback/registration ports 27 (B4.1/B4.2/C4.1/B2.1), residual foreign SQL 19 at 12 sites (owner iterations), owner run-retention API 2
  - 67 consumer port ops not wireable (callables/kernel interfaces)
decisions_needed:
  - A5.1-1: Port-derived operation ids/paths are `<owner>.<port_snake>.<method_snake>` → `/internal/v1/<port>/<method>`; six aliases map onto the wire.md minimal catalog (territories/read, downloads/authorize, runs/request, runs/status, entitlements/check, prescreen/request). May the owner rename ops in its owning B/C iteration (status draft)?
  - A5.1-2: All operations are POST (reads too) so every call carries the command envelope (scope, actor_credential, correlation). Accept, or split reads to GET in v2?
  - A5.1-3: Draft schemas are reflected from consumer port signatures: generic PHP arrays stay untyped objects/arrays, decimal money stays string. Owners tighten them when binding; is draft-with-loose-arrays acceptable for A5.2 compatibility checks?
  - A5.1-4: Idempotency registry: packages/wire defines the port + in-memory/file implementations; the DB table and migration are deferred to the first bound endpoint (B1.1) in the owner's schema. OK?
  - A5.1-5: 67 consumer port ops take callables/kernel interfaces (registration and iteration callbacks) and cannot be wire calls → blocked until B4.1/B4.2/C4.1/B2.1 to be redesigned as events/registries.
  - A5.1-6: 19 residual foreign-SQL data links (12 code sites) marked blocked to their owner iterations; 134 links whose only residue is a table/class name string marked removed (name_only). Confirm the name-only rule.
  - A5.1-7: AzGuard package links: 74 inside identity blocked (0.6 rewrite, B2.1); package links from other services mapped to identity authorization ops.
  - A5.1-8: Typed consumer adapters are written in the owning iterations; only the pilot HttpTerritoryReader exists (unbound). Unavailable adapters stay bound until the owner endpoint exists (no fallback).
  - A5.1-9: The contract gate is tools/bin/contracts (check + doubles) + CI job `contracts`, not a new workspace W-rule. OK?
  - A5.1-10: edufy/wire is pinned in every app's packages path repo (W4) → lock churn in all 15 apps (only kernel/runtime/testing reference + content-hash); opis/json-schema/string/uri added to school's lock.
  - A5.1-11: Images stage contracts/_shared + own + consumed owners (service.json consumes); images were not rebuilt in A5.1 (next image cycle / A5.2).
  - A5.1-12: The contracts generator (gen_contracts.py) stayed in ignored scratch: contracts are now the source of truth, edited by owners. Should a generator be committed instead?
rollback: git revert коммита A5.1 (contracts/, packages/wire, tools, pilot, service.json, locks возвращаются к A4.2).

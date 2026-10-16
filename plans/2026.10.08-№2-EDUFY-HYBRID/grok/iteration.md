# C4.2 — U7b Socratic invariant

base: 33c94f387eddaf4b10298226d3749aec0b4551d0; implementation: dbe46a8106f364db178c639c3e80f2e606db8fc9; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Invariants/Inv70Test.php
ledger: Inv70 moved only by probe --apply actual2passed. Pending38=ai23/root8/commerce6/school1. No test forwarded or delivered-session behavior claimed.

Socratic invariant2 promoted: all media modes and deliberate bypass detection retained under current DI call syntax. Pending38 remain.

local: capabilities path ai SocraticOutputGuard::guard --json and strict preflight exit0:5methods,0capabilities,0tables. php tools/bin/probe C4.2 ai --only=Invariants/Inv70Test.php --apply:exit0,247passed/996assertions/0skipped/23deferred; native guard2cases green.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Invariants/Inv70Test.php`: exit0, 0.12s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 71.56s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=247, passed=247, failed=0, errors=0, skipped=0, deferred=23
ai/AiCore/integration: tests=247, passed=247, failed=0, errors=0, skipped=0, deferred=23
failures: none
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.

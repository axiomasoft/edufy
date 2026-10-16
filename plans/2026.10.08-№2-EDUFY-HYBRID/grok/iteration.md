# C4.2 — U7b native lifecycle declarations

base: c16a341a1469285a54b555c6792e1882ed3d9042; implementation: cf786bfa7969d64b669dd699c357719f6d38e947; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/tests/Feature/Invariants/LifecycleRegistryCoverageTest.php
ledger: LifecycleRegistryCoverage moved only by probe --apply, actual1 case. Pending33={'ai': 19, 'commerce': 6, 'school': 1, 'root': 7}. No fake Platform registry or global detector was introduced; global delivery debt unchanged.

Native lifecycle declaration1 case promoted: eight actual policies/erasures and registration order; Platform effects remain D2.1. Pending33 remain.

local: Eight owning retention policy model() preflights + strict readiness exit0; no capabilities enabled. php tools/bin/probe C4.2 ai --only=Invariants/LifecycleRegistryCoverageTest.php --apply:exit0,280passed/1139assertions/0skipped/19deferred; actual declaration case green first run. Actual Kernel registry resolves each concrete owning policy/handler; it is not a double.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Invariants/LifecycleRegistryCoverageTest.php`: exit0, 0.13s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.17s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 77.12s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=280, passed=280, failed=0, errors=0, skipped=0, deferred=19
ai/AiCore/integration: tests=280, passed=280, failed=0, errors=0, skipped=0, deferred=19
failures: none
not_run: Platform global lifecycle execution/delivery remains D2.1, not covered by declaration metadata. Nested-owner/deferred AI principal architecture is awaiting owner; writable /workspace and mirror green CI unresolved. Real providers/SocKit/sandbox absent per owner; no closing full gate.
rollback: revert this unit; keep durable pending work and compatible decoders.

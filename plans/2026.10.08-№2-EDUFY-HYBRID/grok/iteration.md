# C4.2 — TOOLS native capability preflight

base: b4a26651092d16b1f16328dc0a8ef7988ace08e4; implementation: 97f8f3d2c7fd0429032d735b52ac99429d0e19eb; status: in_progress (item).
paths: tools/bin/capabilities, tools/tests/static-arch/CapabilityPathTest.php, architecture/ledger/hybrid-progress.json, plans/2026.10.08-№2-EDUFY-HYBRID/status.json, plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-C-proposals.md, tools/tests/ci-negatives.sh
ledger: No pending or debt dispositions changed. Tool regression stored in current C4.2 evidence; no service test-migration row fabricated.

Capability preflight now detects native ServiceCatalog guards; actual-entry regression prevents a false empty admission chain.

local: php tools/tests/static-arch/run.php -> expected red exit1,14rules/1failed/0errors; after fix exit0,14rules/0failed/0errors. Native path now lists identity.privacy_review OFF and school.identity.parent_relationships available(owner identity); no capability enabled.
checks:
- `tools/vendor/bin/pint tools/tests/static-arch/CapabilityPathTest.php`: exit0, 0.15s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.13s.
- `bash tools/bin/gate --only=identity,ai --suites`: exit0, 142.69s.
service-suites identity: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
identity/Identity/application: tests=65, passed=65, failed=0, errors=0, skipped=0, deferred=0
identity/Identity/integration: tests=65, passed=65, failed=0, errors=0, skipped=0, deferred=0
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=135, passed=135, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=135, passed=135, failed=0, errors=0, skipped=0, deferred=37
failures: Confirmed preflight omission with one failing rule and fixed the parser; added actual-entry regression. Separately mirror Actions jobs did not start due account billing/spending limit (run38812964958); owner input requested and exact blocker persisted. No workflow bypass or blind rerun. First foreground gate exit1 at negatives:46pass/1fail. Its positive-control static copy omitted the CLI and capabilities manifest required by the new rule. Included both real inputs in the disposable copy; no weakening of discovery/expectations. Previous green Pint bytes reused with hash proof; affected negatives and gate repeated after this fixture change.
not_run: Live transport/provider and OS SIGKILL; whole-item closing/full (writable /workspace pending); GitHub ci-gate cannot start until account billing is resolved.
rollback: revert this unit; keep durable pending work and compatible decoders.

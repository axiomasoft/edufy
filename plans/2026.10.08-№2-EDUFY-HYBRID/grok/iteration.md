# C4.2 — U7b cross-border policy

base: ad2d8fb0253401e7d885412977fe70b11a557595; implementation: 3a3947788a0ce49897909f22e44c2c38846632f8; status: in_progress (item).
paths: apps/ai/bootstrap/catalog/capabilities.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, modules/ai/AiCore/tests/Feature/Compliance/CrossBorderGateTest.php
ledger: CrossBorder moved only by probe --apply, actual13 cases. Pending34={'ai': 20, 'commerce': 6, 'school': 1, 'root': 7}. Frozen dossier/calendar assertions unchanged; no live transfer, new provider or new legal-policy decision.

Native cross-border13 cases promoted with explicit consent facts; report reader enabled, production recording remains refused. Pending34 remain.

local: capabilities path for assessment/notification/gate/dispatch/report/console inspected: all owning AI tables, no foreign SQL. Enabled only CrossBorderReport::execute; catalogs regenerated. Strict fresh reports [{"entry":"CrossBorderInteractiveGate::authorize","methods":17,"off_owner_flags":[]},{"entry":"DispatchInteractiveTransfer::execute","methods":20,"off_owner_flags":[]},{"entry":"RegisterRecipientAssessment::execute","methods":2,"off_owner_flags":[]},{"entry":"RecordRknNotification::execute","methods":8,"off_owner_flags":[]},{"entry":"CrossBorderReport::execute","methods":1,"off_owner_flags":[]},{"entry":"CrossBorderReportCommand::handle","methods":1,"off_owner_flags":[]}]. php tools/bin/probe C4.2 ai --only=Compliance/CrossBorderGateTest.php --apply:exit0,279passed/1082assertions/0skipped/20deferred; actual file13 green first run.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Compliance/CrossBorderGateTest.php`: exit0, 0.12s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.18s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 77.02s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=279, passed=279, failed=0, errors=0, skipped=0, deferred=20
ai/AiCore/integration: tests=279, passed=279, failed=0, errors=0, skipped=0, deferred=20
failures: none
not_run: Actual provider transfer, current external compliance verdicts and sandbox are unverified/absent. Production recording is blocked by 1d726c42. Live owner commands/transport, OS SIGKILL, full closing, mirror green CI remain unconfirmed; /workspace still absent.
rollback: revert this unit; keep durable pending work and compatible decoders.

decisions_needed: existing nested owner→AI user commands need an approved AI-audience/deferred principal propagation mechanism; Identity exchange currently requires an Identity LoginSession. See wave-C-proposals.md (2026-10-16). No cookie forwarding, payload actor trust, wrong-audience validation or speculative delegation protocol implemented. Native migration continues.

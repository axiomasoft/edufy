# C4.2 — DEBT-ai credit spend report

base: 887b30aff07c3fe90c8dde371ea477d4b13569f5; implementation: 7a14c363b1eadcd3a4b788022756d123c84161bf; status: in_progress (item).
paths: apps/ai/bootstrap/catalog/capabilities.json, apps/ai/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, contracts/commerce/http/v1/operations.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/AiCoreServiceProvider.php, modules/ai/AiCore/src/Application/Ports/Commerce/CreditLedgerQuery.php, modules/ai/AiCore/src/Application/Reconciliation/CreditSpendReport.php, modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpCreditActivity.php, modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceCreditLedgerQuery.php, modules/ai/AiCore/src/Presentation/Console/CreditSpendReportCommand.php, modules/ai/AiCore/tests/Feature/Reconciliation/CreditSpendReportTest.php
ledger: CreditSpendReport moved by probe --apply (actual10), then actual12 per-file runner facts refreshed after two added attribution controls. Pending37=ai22/root8/commerce6/school1. entriesFor changed from blocked legacy collection to declared current API; 46 current query-port mappings updated, owner consumer metadata and app consumes staged. Legacy repair selectors remain pending C4.2; no forward disposition invented.

Read-only Commerce report wired; native12 cases cover paging, task/reservation attribution and explicit school CLI. Pending37 remain.

local: Fresh capability reports plus strict readiness: [{"entry":"CreditSpendReport::execute","methods":4,"unavailable_owner_flags":[]},{"entry":"CreditSpendReportCommand::handle","methods":1,"unavailable_owner_flags":[]},{"entry":"HttpCreditActivity::entriesFor","methods":2,"unavailable_owner_flags":[]}]. Enabled only native report and console owner flags; catalogs regenerated. php tools/bin/probe C4.2 ai --only=Reconciliation/CreditSpendReportTest.php --apply: first254passed/2failed/1021assertions; fixed257passed/1027assertions/0skipped/22deferred. Subsequent php tools/bin/test ai CreditSpendReportTest: exit0,12passed/35assertions/0skipped/22deferred; canonical facts storage/hybrid/local/laae1bb872c/AiCore.json.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/AiCoreServiceProvider.php modules/ai/AiCore/src/Application/Ports/Commerce/CreditLedgerQuery.php modules/ai/AiCore/src/Application/Reconciliation/CreditSpendReport.php modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpCreditActivity.php modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceCreditLedgerQuery.php modules/ai/AiCore/src/Presentation/Console/CreditSpendReportCommand.php modules/ai/AiCore/tests/Feature/Reconciliation/CreditSpendReportTest.php`: exit0, 0.55s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.17s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 127.2s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=259, passed=259, failed=0, errors=0, skipped=0, deferred=22
ai/AiCore/integration: tests=259, passed=259, failed=0, errors=0, skipped=0, deferred=22
failures: First probe kept file pending: repeating numeric keys from page generators caused LazyCollection chunk to overwrite first-page entries (expected5,actual3). Report now normalizes values before chunking; the two-page regression proves the fix. Second failure was a negative fixture without an explicit platform context; test now sets the actual operator context, production refusal unchanged. System rule67 protects paged consumers. Added ambiguity and other-school attribution controls, both green on first scoped run.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.

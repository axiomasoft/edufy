# C4.2 — U7b provider identification

base: e6c3bf59de44549d7795a92f2cc888ba6e23cf61; implementation: b150a717c2f1f1387285ccbf59958473056a6e77; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Interactive/ProviderIdentificationRejectionTest.php, modules/content/ContentStudio/tests/Feature/ProviderIdentificationRejectionTest.php
ledger: AI source row replaced_by actual Content target, target moved only by probe --apply actual3cases. Pending41=ai26/root8/commerce6/school1; C4.3 unchanged45.

Three unchanged provider refusal cases execute on Content; foreign executable dependency removed from AI. Pending41 remain.

local: capabilities path content ProviderRegistry::registerVideo --json:2methods,0guards,0tables; strict preflight exit0. php tools/bin/probe C4.2 content --only=ProviderIdentificationRejectionTest.php --apply after separate tooling fix: exit0,12passed/35assertions,0skipped,23deferred; target3passed. Library no-tests1deferred stays zero evidence.
checks:
- `tools/vendor/bin/pint modules/content/ContentStudio/tests/Feature/ProviderIdentificationRejectionTest.php`: exit0, 0.14s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai,content --suites`: exit0, 81.46s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=241, passed=241, failed=0, errors=0, skipped=0, deferred=26
ai/AiCore/integration: tests=241, passed=241, failed=0, errors=0, skipped=0, deferred=26
service-suites content: 9 suites, passed 6, no-tests 0, skeleton 3 (neither counted as passed), failed 0
content/ContentStudio/unit: tests=1, passed=1, failed=0, errors=0, skipped=0, deferred=1
content/ContentStudio/application: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=23
content/ContentStudio/integration: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=23
failures: Initial probe report-parser refusal was fixed/pushed separately as f0c533a9. Retried affected probe after parser change; no provider refusal assertion changed or skipped.
not_run: No real provider installed; generation/publication/cross-service delivery remain separate. Live sandbox and SocKit absent by owner; /workspace prerequisite and mirror CI billing remain external. No closing full gate.
rollback: revert this unit; keep durable pending work and compatible decoders.

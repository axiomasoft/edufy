# C4.2 — U7b registry settings

base: 505b18df3dcbe39283ecfc4486c7868b8e8e5199; implementation: 73db592fef6b58405612394e2bfa8b00774fbf72; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/Application/Registry/ResolveEffectiveAutonomy.php, modules/ai/AiCore/tests/Feature/Interactive/SettingsSeedTest.php, modules/ai/AiCore/tests/Feature/Registry/AgentRegistryCoverageTest.php, modules/ai/AiCore/tests/Feature/Registry/AgentRegistryTest.php
ledger: Three owner target files moved through probe (8/3/2actualcases), root AgentRegistryCoverage replaced_by owner target. Pending52=ai34/root11/commerce6/school1. Source A1 untouched. Scope includes local policy consumer behavior and registry metadata, not Platform settings persistence or live entitlement acceptance.

Native registry hard floors restored; registry8, relocated coverage3 and settings2 promoted with actual JUnit counts. Pending52 remain.

local: capabilities path ai AgentRegistryImpl::effectiveAutonomy ->exit0, own resolve capability already available. Registry red probe:177passed/2failed,704assertions (missing floor guard; fixture assumed default false agent was true). Corrected own guard and explicit enabled fixture. Registry probe --apply ->exit0,183passed,725assertions,0skip; moved2files actual8+3. Settings probe --apply ->exit0,185passed,733assertions,0skip; moved2actualcases. Tool serializer preflight failure255 was isolated/fixed/pushed in9d0d8561 before these runs; no test run or ledger write occurred then.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Application/Registry/ResolveEffectiveAutonomy.php modules/ai/AiCore/tests/Feature/Interactive/SettingsSeedTest.php modules/ai/AiCore/tests/Feature/Registry/AgentRegistryCoverageTest.php modules/ai/AiCore/tests/Feature/Registry/AgentRegistryTest.php`: exit0, 0.18s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.17s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 55.73s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=185, passed=185, failed=0, errors=0, skipped=0, deferred=34
ai/AiCore/integration: tests=185, passed=185, failed=0, errors=0, skipped=0, deferred=34
failures: Native floor regression reproduced: local enum override auto reached effectiveAutonomy for hard-floor HomeworkCheck; ResolveEffectiveAutonomy now rejects weakening mandatory owner metadata, with HomeworkCheck and ReportDictation dataset. Entitlement fixture initially assumed Recommendations default_enabled=true (catalog false); corrected by explicit local enable before proving Commerce-unconfigured still refuses. Serializer preflight issue isolated in prior tooling unit. No guard or test was skipped.
not_run: No actual LLM/Commerce sandbox, live owner command or OS SIGKILL proof. Full gate still requires writable /workspace, and mirror ci-gate remains externally billing-blocked. This is component/native-registry evidence.
rollback: revert this unit; keep durable pending work and compatible decoders.

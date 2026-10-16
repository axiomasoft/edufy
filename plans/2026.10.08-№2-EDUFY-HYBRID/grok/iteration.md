# C4.2 — U7b isolation perimeter

base: ea1f65aa39ee7eb209c97ac0a585d09723619b39; implementation: 22af421250c33fc3fb1364ad69835a1d0e1d854c; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Invariants/Inv80_PerimeterTest.php, tools/tests/static-arch/IsolationPerimeterTest.php
ledger: Only latest source rows (AI a4_1, root a5_2) replaced_by actual static target; historical root a4_1 pending:A5.2 retained byte-for-byte/semantic equality. No service pending file promoted by hand. New target actual named runner counts recorded. Pending35=ai21/root7/commerce6/school1. Government Inv80PerimeterTest remains pending:D2.1 unchanged.

Two perimeter files replaced by workspace AST/source audit3 actual rules; discovery nonempty, Government runtime stays D2.1. Pending35 remain.

local: php tools/tests/static-arch/run.php:exit0,27rules,0failed,0errors; actual target3 named rules. No owner use-case invoked and no foreign capability enabled. AST reads literal Platform metadata and resolved AI PersonalData declarations, including required KnowledgeMapEntry/AiTaskPayload/AiSession/AiVlmResult; nonempty Government production scan and alias negative. All source inputs already covered by ci-negatives B6 modules copy.
checks:
- `tools/vendor/bin/pint tools/tests/static-arch/IsolationPerimeterTest.php`: exit0, 0.12s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.18s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 125.31s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=259, passed=259, failed=0, errors=0, skipped=0, deferred=21
ai/AiCore/integration: tests=259, passed=259, failed=0, errors=0, skipped=0, deferred=21
failures: Static audit passed first run. First recorder assumed both source rows were in a4_1; an assertion found root historical pending:A5.2 and stopped before writing. A dependent helper call then refused the absent info file, no gate or commit occurred. Recorder now resolves/validates all latest row positions before mutation and verifies historical row preservation; orchestration stops on nonzero preparation exit (rule69). Resource cleanup after tests/gates finished: doctor prune dry+actual exit0, no selected objects,27.6GiB unchanged; cache259.3MB/reclaimable0 left untouched.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.

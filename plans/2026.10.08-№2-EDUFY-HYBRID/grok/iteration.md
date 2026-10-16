# C4.2 — TOOLS probe empty companion

base: 7ea0c26c31aa8125d6a8c22f55f3542064dc8861; implementation: f0c533a95ea7d83a1d779796c760eb2a0cdf2089; status: in_progress (item).
paths: tools/bin/lib/probe-results.php, tools/tests/static-arch/ProbeRunnerCountsTest.php
ledger: No promotion or pending disposition. Provider relocation draft saved/restored separately; pending42 unchanged.

Probe accepts canonical empty companion reports as zero evidence, retaining actual per-file counts and refusal of malformed reports.

local: php tools/tests/static-arch/run.php: initial exit2 from unsupported toThrow on the minimal runner; changed to its existing explicit catch/assert pattern. Fixed exit0:24rules,0failed,0errors. Replayed actual failed content probe summaries l6637a70172 with new parser: native target3passed/0failed/0errors/0skipped; declared Library no-tests contributes no files. No service test or promotion claimed from replay.
checks:
- `tools/vendor/bin/pint tools/bin/lib/probe-results.php tools/tests/static-arch/ProbeRunnerCountsTest.php`: exit0, 0.13s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.17s.
- `bash tools/bin/gate --only=content --suites`: exit0, 72.51s.
service-suites content: 9 suites, passed 6, no-tests 0, skeleton 3 (neither counted as passed), failed 0
content/ContentStudio/unit: tests=1, passed=1, failed=0, errors=0, skipped=0, deferred=1
content/ContentStudio/application: tests=9, passed=9, failed=0, errors=0, skipped=0, deferred=23
content/ContentStudio/integration: tests=9, passed=9, failed=0, errors=0, skipped=0, deferred=23
failures: Provider relocation probe exit1 invalid runner summary Library.json: deferred-only companion has no files map. Fixed narrow recognition of canonical no-tests/skeleton empty reports; wrong service/count/exit or passed-without-facts still rejected. Added actual-report replay and two regression rules. First static run used an unsupported expectation method and stopped; corrected to established explicit exception assertions. A replay attempt used a missing log name and correctly refused; select the single captured run by its actual run_id instead.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.

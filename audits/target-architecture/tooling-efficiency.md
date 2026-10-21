# P2.8 — tooling corrections and fixture preparation measurement

2026-10-21. Isolated branch `feat/target-architecture-p14-review-fix`, base HEAD
`7d63f385e357c0d4517552fcbbd7e2d2f02b262f`; acceptance base remains `main`.

W11 now rejects unsupported schema keywords recursively, including unused properties/items,
and uses regex modifier `D`. Property names and enum data remain data. Invalid regexes fail
before instance validation. Gate/CI run schema, context, exporter, copy and cleanup regressions.
Workflow labels and Agent_Task_Envelope use current derived inputs. P2.2/D15 implementation
is outside this correction and was not changed.

## Paired negative scripts

F4/F5/F6/F8 were implemented before the baseline. The paired runs differed only in
`tools/tests/lib/workspace-copy.sh`. No concurrent P2.2 changes ran. Both used the existing tools
image `sha256:fa3180ba8bddc2867fa4061292acef0049ceb9311c2166c82ee55e7d5c12f45c`,
PHP 8.5.8, rootless container UID/GID 0:0, `/app` bind mount and `/tmp` tmpfs.
Existing vendor/private snapshots were reused. Commands ran sequentially, once per script per
candidate, without database resources. The original default `COMPOSER_NEGATIVE=0` was retained;
the optional Composer/network case and its CI selection remain unchanged.

Invocation: `EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 docker compose -f docker/compose.tools.yaml run
--rm --no-deps -T --entrypoint php tools`, with an ephemeral PHP measurement harness on stdin.
It timed `proc_open(['bash', '-x', 'tools/tests/<name>.sh'])` through `proc_close`, captured output
and compared the complete ordered PASS/FAIL lines. Container startup is outside these times.

| Script | PASS cases before / after | Total before, s | Total after, s | Exit before / after |
|---|---:|---:|---:|---|
| `ci-negatives.sh` | 56 / 56 | 103.055 | 98.354 | 0 / 0 |
| `workspace-negatives.sh` | 26 / 26 | 76.608 | 21.160 | 0 / 0 |
| `contracts-negatives.sh` | 88 / 88 | 55.356 | 48.373 | 0 / 0 |

All **170 original case identities, statuses and diagnostics assertions are retained**; complete
ordered PASS lines are saved below. Between the paired runs, original negative-script sources,
check selection, acceptance base, baseline and provider route stayed unchanged. Script total
includes validation and all setup. `contracts-negatives`
uses its own unchanged copier: its timing difference is environmental variation, not an attributed
optimization. The earlier ~515 s G1 is hotspot context, not the comparison denominator.

## Fixture setup and equivalence

The initial script tracer passed PS4 through the environment; Bash reset it at startup, so only
whole-script times from that run are valid. A single cheap probe confirmed this. Negative scripts
were not repeated. Setup was measured separately with the same matched 26-copy workload on each
candidate, using explicit `PS4='+$EPOCHREALTIME '; set -x` inside Bash. Each sample spans
`d=$(workspace_copy)` including removal of the previous case. The first after sample includes seed
creation. Discovery counts are actual `find` calls in this trace.

| Preparation workload | Before | After |
|---|---:|---:|
| Copies | 26 | 26 |
| Setup total, s | 58.298 | 6.869 |
| First copy, s | 2.266 | 1.186 |
| Median copy, s | 2.240 | 0.231 |
| Discovery calls | 208 | 8 |
| Fixture entries (files, directories, symlinks) | 5893 | 5893 |

The matched setup workload fell **88.2%**;
workspace negative total fell **72.4%**.
These are single paired measurements; pure validation time was not separately timed or inferred
by subtracting the independent setup benchmark.

Before/after full inventories compare exactly (zero differing entries). Inventory records sorted
relative paths, directory markers, SHA-256 file contents and symlink targets; timestamps are excluded.
Selected source inventories match the copies and remain unchanged after both script runs.
Both setup benchmarks also produced this identical inventory:

`38506200ed1f4207b9d180710ef71bf3bdd5d2db586b079e9e8f3c151ddfe506`

Helper SHA-256 before: `045a81384cd1abbccd2b0111c065de2e3195b6dbc52e4b21f0b0e114ee6715cc`.

Helper SHA-256 after: `5821a24c75f760514559f11edee564feae6eac9e0f76e2c006eaca0091209920`.

The helper batches file copies and prunes the already excluded app vendor traversal. One seed
exists only inside the caller's disposable TMP and is never modified after publication. Every case
is a separate `cp -a` copy, with no hardlinks to source/seed and no cache across invocations.
Both seed and case publication are atomic; discovery/copy failures return nonzero, clean partial
staging directories and print no successful fixture path. Existing .gitignore placeholders, empty
directories, paths with spaces, tools/metadata and optional version exceptions are retained.

## Focused checks

All commands below executed; no full gate or service suite ran. V1–V4 and final G1 belong to the
conductor and remain pending.

| Command (inside tools container unless labelled host) | Result |
|---|---|
| `php tools/tests/workspace-schema.php` | exit 0, 73 pass (original 54 + 19) |
| `php tools/tests/workspace-context.php` | exit 0, 100 assertions PASS |
| `php tools/tests/contracts-export.php` | exit 0, 1000 passed |
| `bash tools/tests/suite-cleanup.sh` | exit 0, 11 pass |
| `bash tools/tests/workspace-copy.sh` | exit 0, 9 pass |
| Host `php8.4 -l tools/bin/lib/workspace.php` and `php8.4 -l tools/tests/workspace-schema.php` | exit 0 |
| Host `tools/vendor/bin/pint --test tools/bin/lib/workspace.php tools/tests/workspace-schema.php` | exit 0 |
| Host Bash syntax, workflow YAML parse/wiring assertions, `git diff --check` | exit 0 |

Cleanup checks invoke the real suite in an isolated miniature repository with Docker mocked in PATH.
They verify one exact project-scoped `compose --profile db down -v --remove-orphans`, successful
exit, Composer/startup/test errors, no-tests (3), environment refusal (2), cleanup failures and
HUP/INT/TERM exits 129/130/143. Each invocation has a 10 s kill timeout; signals come from the
foreground mock before it returns, so traps do not wait on a hung child.

Copy regression checks the complete expected path/content inventory; an in-place mutation,
deletion and addition in one case leave the next case and source unchanged. Missing required
input, injected discovery, seed-copy and case-copy failures all fail closed. Source inventory
is compared again after all failures.

The first container mock run exposed `/tmp` mounted `noexec` (cleanup exit 126). Both regression
scripts now keep executable mocks in automatically removed `storage/hybrid` temporary directories,
consistent with existing focused PHP tests. The corrected mock run passed 11 + 9 cases. This
post-measurement test-only portability repair changes no selected fixture source or negative script.

Ephemeral raw evidence on the executor host: `/tmp/p28-before.json`, `/tmp/p28-after.json`
(full inventories, ordered cases, totals and source-unchanged flags), `/tmp/p28-copy-before.json`,
`/tmp/p28-copy-after.json` (all 26 setup samples and discovery counts), `/tmp/p28-focused.log`
(PHP results and initial noexec failure), `/tmp/p28-mocks.log` (corrected mock regressions).
The reproducible algorithm, hashes, counts and ordered identities are preserved in this document;
temporary outputs are not product changes.

## Original case identities

SHA-256 is over the UTF-8 ordered PASS lines joined by `\n` without a trailing newline.

<details>
<summary>ci-negatives: 56 identical PASS lines</summary>

SHA-256: `fca6a5026287f51587b9936dac5e5009e14538e20c5a51d6277b9df66954901c`

```text
PASS B1 impact selects only school (exit 0)
PASS B1 control: isolation gate (school) passes before the probe (exit 0)
PASS B1 isolation gate (school) fails on a government class (exit 1)
PASS B1 report names Government\Domain\Models\Country (owner government)
PASS B1 gate refuses an empty report of a service with modules (exit 1)
PASS B1 gate refuses a report whose service is not its file (exit 1)
PASS B1 gate refuses a report that dropped one module (exit 1)
PASS B1 gate refuses a report without a PHPStan run (exit 1)
PASS B1 gate refuses a PHPStan run that analysed no files (exit 1)
PASS B1 gate refuses a report for a file without service manifest (exit 2)
PASS B1 deptrac fails on Domain -> Infrastructure (exit 1)
PASS B1 deptrac baseline copy passes (exit 0)
PASS B2 impact selects owner government and its consumers (exit 0)
PASS B2 contracts compat fails (N-1 consumer loses region_code) (exit 1)
PASS B3 unknown path selects every service (exit 0)
PASS B3 module dir of no service selects every service (exit 0)
PASS B3 chassis package selects every service (exit 0)
PASS B3 docs-only change selects no service (exit 0)
PASS B3 git-quoted non-ASCII docs path is docs, not unknown (exit 0)
PASS B3 unresolvable base fails closed (exit 2)
PASS B3 empty change list fails closed (exit 2)
PASS B3 undeclared consumer (academy) refused by contracts check (exit 1)
PASS B4 impact selects school (exit 0)
PASS B4 workspace check fails on the stale school lock (exit 1)
PASS B5 pint --test fails on a badly formatted changed file (exit 1)
PASS B6 static-arch copy passes (exit 0)
PASS B6 LLM SDK import outside AiCore Infrastructure/Llm fails (exit 1)
PASS B6 foreign DB::table() fails TableOwnership (exit 1)
PASS B6 scanning a missing tree is an error, not a pass (exit 2)
PASS B6 TableOwnership refuses a scan with no ownership manifest (exit 2)
PASS B7 active ledger copy is complete (exit 0)
PASS B7 expired deferral is refused (exit 1)
PASS B7 unknown deferral is refused (exit 1)
PASS B7 missing active input is refused (exit 1)
PASS B7 duplicate active path is refused (exit 1)
PASS B7 moved module needs its recorded runner result (exit 1)
PASS B7 empty replacement cannot discard assertions (exit 1)
PASS B7 empty requirement cannot discard assertions (exit 1)
PASS B7 appended history cannot override active (exit 0)
PASS B7 historical and active row order is irrelevant (exit 0)
PASS B7 unregistered discovered file is refused (exit 1)
PASS B8 control: container sweep (school) passes on the untouched tree (exit 0)
PASS B8 container sweep fails on a class whose port is not bound (exit 1)
PASS B8 container sweep refuses a non-empty known list (closed baseline, owner decision R2) (exit 1)
PASS B9 ci-gate passes when every job succeeded (exit 0)
PASS B9 ci-gate fails on a failed job (exit 1)
PASS B9 ci-gate fails on a cancelled job (exit 1)
PASS B9 ci-gate fails on a skipped matrix job although impact selected services (exit 1)
PASS B9 ci-gate accepts a matrix job skipped because impact selected nothing (exit 0)
PASS B9 ci-gate fails on a skipped non-matrix job even if impact selected nothing (exit 1)
PASS B9 ci-gate fails when impact failed (its skipped dependants are not 'nothing to test') (exit 1)
PASS B9 ci-gate fails when a required job is missing from needs (exit 1)
PASS B9 ci-gate fails on a job it does not know (exit 1)
PASS B9 ci-gate refuses empty input (exit 2) (exit 2)
PASS B9 ci-gate needs == REQUIRED == every job of tests.yml (exit 0)
PASS probes removed from the vendor mirror
```

</details>

<details>
<summary>workspace-negatives: 26 identical PASS lines</summary>

SHA-256: `cb371c0fc070e126efefe7e20c181e3a521939cd857160d6c835f4c1f2f86aec`

```text
PASS baseline copy passes (exit 0)
PASS invalid service manifest (W11) (exit 1)
PASS missing service display name (W11) (exit 1)
PASS invalid data classification (W11) (exit 1)
PASS malformed service JSON (W11) (exit 1)
PASS invalid module metadata (W11) (exit 1)
PASS module in two apps / app requires foreign module (exit 1)
PASS app path repository of another service (exit 1)
PASS path repo without explicit version (exit 1)
PASS path repo forcing symlink (exit 1)
PASS package requires module (exit 1)
PASS package source names module namespace (exit 1)
PASS package source names a module class in a literal (review A F1) (exit 1)
PASS package source names an owned table (review A F1) (exit 1)
PASS module requires module of other service (exit 1)
PASS module declares wrong owner service (exit 1)
PASS stale lock after module composer.json change (exit 1)
PASS stale lock after app composer.json change (exit 1)
PASS third-party version mismatch across apps (exit 1)
PASS bff owning a module (exit 1)
PASS migration references a table of a module it does not require (exit 1)
PASS generated manifest drift after service.json change (exit 1)
PASS generated dependency graph drift (W8) (exit 1)
PASS missing module card (W8) (exit 1)
PASS obsolete module card (W8) (exit 1)
PASS generated app file drift (W10) (exit 1)
```

</details>

<details>
<summary>contracts-negatives: 88 identical PASS lines</summary>

SHA-256: `80fd0e5852ed3c8bc16d6f3a4089f38ef32cb9ef89782ab646de7f9c45feefe9`

```text
PASS baseline copy passes (exit 0)
PASS domain metadata accepted (exit 0)
PASS missing implementation reference (exit 1)
PASS legacy schedule on current input (exit 1)
PASS unknown contract reference (exit 1)
PASS foreign operation reference (exit 1)
PASS consumer checks need no migration or plan tree (exit 0)
PASS consumer port requires consumer_service (exit 1)
PASS consumer port requires consumer_module (exit 1)
PASS consumer port requires port (exit 1)
PASS consumer port requires method (exit 1)
PASS consumer service must exist (exit 1)
PASS module must belong to its consumer service (exit 1)
PASS consumer module requires composer metadata (exit 1)
PASS port must resolve through production PSR-4 (exit 1)
PASS port interface file must exist (exit 1)
PASS port file must declare the named interface (exit 1)
PASS method must be declared in the interface (exit 1)
PASS comments and strings cannot declare a port method (exit 1)
PASS specific PSR-4 prefix and directory arrays resolve without loading code (exit 0)
PASS unavailable adapter must resolve ("SchoolOrg\\Infrastructure\\Unavailable\\TerritoryReader") (exit 1)
PASS unavailable adapter must resolve ("") (exit 1)
PASS unavailable adapter must resolve (null) (exit 1)
PASS unreferenced unavailable adapters count classes, not throws, without failing (exit 0)
PASS ports must be a list (exit 1)
PASS port entries must be objects (exit 1)
PASS consumes an op the owner does not provide (exit 1)
PASS provides drifts from operations.json (exit 1)
PASS example outside the owner schema (exit 1)
PASS operation path outside /internal/v1 (no RPC by class/method) (exit 1)
PASS client calls an op not declared in consumes (exit 1)
PASS error catalogue drift (exit 1)
PASS compat: unchanged contracts are compatible (exit 0)
PASS compat: response field dropped (N-1 consumer needs it) (exit 1)
PASS compat: response field type changed (exit 1)
PASS compat: request gains a required field (exit 1)
PASS compat: request widening (field becomes optional) is compatible (exit 0)
PASS compat: operation removed (exit 1)
PASS compat: draft operation removed with an owner waiver (exit 0)
PASS compat: waiver rejects missing change identity (exit 1)
PASS compat: waiver rejects empty change identity (exit 1)
PASS compat: waiver rejects malformed change identity (exit 1)
PASS compat: waiver rejects foreign change identity (exit 1)
PASS compat: waiver rejects legacy change identity (exit 1)
PASS compat: waiver rejects missing reason (exit 1)
PASS compat: waiver rejects empty reason (exit 1)
PASS compat: waiver cannot authorize another operation (exit 1)
PASS compat: waiver cannot retire a non-draft operation (exit 1)
PASS compat: event payload format changed (exit 1)
PASS compat: shared command envelope gains a required field (exit 1)
PASS compat: active operation removal requires a cutover entry (exit 1)
PASS compat: active operation removal with a cutover entry (exit 0)
PASS compat: draft operation removal with a cutover entry (exit 0)
PASS cutover entry cannot name a surviving operation (exit 1)
PASS compat: cutover cannot waive changes to a surviving active operation (exit 1)
PASS cutover replacement must exist (exit 1)
PASS compat: cutover accepts an existing replacement (exit 0)
PASS cutover rejects duplicate operation identities (exit 1)
PASS compat: duplicate cutover operation cannot bypass compat (exit 1)
PASS cutover rejects duplicate identities across registry files (exit 1)
PASS compat: cutover loads every registry file (exit 0)
PASS cutover schema rejects $j["unexpected"]=true; (exit 1)
PASS cutover schema rejects unset($j["events"]); (exit 1)
PASS cutover schema rejects $j["operations"]=(object)[]; (exit 1)
PASS cutover schema rejects $j["owners_removed"]=["school"]; (exit 1)
PASS cutover schema rejects $j["operations"]=[["operation"=>"government.territories.read","replacement"=>null,"reason"=>" "]]; (exit 1)
PASS cutover schema rejects $j["operations"]=[["operation"=>"government.territories.read","replacement"=>null,"reason"=>"probe","unexpected"=>true]]; (exit 1)
PASS cutover schema rejects $j["events"]=[["from"=>"../school/events/contingent.class_enrollment.reassigned/v1.schema.json","to"=>null,"reason"=>"probe"]]; (exit 1)
PASS cutover schema rejects $j["events"]=[["from"=>"school/events/contingent.class_enrollment.reassigned/v1.schema.json","to"=>null,"reason"=>"probe","unexpected"=>true]]; (exit 1)
PASS cutover rejects invalid JSON (exit 1)
PASS cutover requires a linked ADR (missing) (exit 1)
PASS cutover requires a linked ADR (unlinked) (exit 1)
PASS compat: event removal requires a cutover entry (exit 1)
PASS compat: event removal with an exact cutover entry (exit 0)
PASS compat: cutover move rejects changed event payload (exit 1)
PASS compat: cutover move permits only producer and location changes (exit 0)
PASS compat: cutover event comparison canonicalizes object keys (exit 0)
PASS compat: cutover move preserves example payloads (exit 1)
PASS compat: cutover does not ignore payload producer fields (exit 1)
PASS cutover source event must be removed (exit 1)
PASS cutover event target must exist (exit 1)
PASS compat: cutover missing target cannot waive event removal (exit 1)
PASS cutover rejects duplicate source event identities (exit 1)
PASS cutover owner must be removed (exit 1)
PASS cutover rejects duplicate owner entries (exit 1)
PASS compat: operation entry alone cannot retire an owner (exit 1)
PASS compat: cutover permits a listed owner and its listed operation (exit 0)
PASS compat: owner entry alone cannot retire its operations (exit 1)
```

</details>

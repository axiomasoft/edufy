# E09a — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 (Cursor Agent); default effort for this session.
- **Mode:** review с доведением до PASS (RUNBOOK): при дефекте acceptance — правки в scope этапа + перепрогон; writable: продукт в scope, `evidence/E09a/hashes.txt` при изменениях, этот файл; on PASS also `progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`, `evidence/E09a.md`. Эта сессия: дефектов acceptance не найдено, **продукт не менялся**.
- **Executor claims in `evidence/E09a.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — 555 lines `git status --short` (branch `feat/edufy-core`); E09a hashed paths match recorded digests; not a clean commit |
| `evidence/E09a/hashes.txt` | **13/13 match** — `sha256sum -c` on every listed PHP path equals recorded digest (HEAD/date lines skipped) |

Hashes verified (all OK; full list in `evidence/E09a/hashes.txt`).

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/RUNBOOK.md`, `CONTINUATION.md`, `progress.md`, `stages/E09a.md`, `evidence/E09a.md`, `evidence/E09a/hashes.txt`, `evidence/E08-review.md` (format reference)
- `docs/03_Dev/design/14_CONTENT_PIPELINE.md` (§4 adapters, §6 billing on task complete — spot-checked against gateway/dispatch flow)
- `Modules/ContentStudio/src/Infrastructure/Pipeline/AgentRunnerGateway.php`
- `Modules/ContentStudio/src/Application/Content/Providers/DispatchVidGenerationJob.php`
- `Modules/ContentStudio/src/Application/Content/Pipeline/DispatchGenerationJobs.php`
- `Modules/ContentStudio/src/Application/Content/Pipeline/RetryGenerationJob.php`
- `Modules/ContentStudio/src/Contracts/ProviderDispatchOutcome.php`
- `Modules/ContentStudio/src/Application/Content/Providers/ResolveProvider.php`, `CrossBorderTransferGate.php`, `Infrastructure/Providers/ProviderRegistry.php`
- Target tests: `ProductionCreditsTest.php`, `GenerationRetryTest.php`, `ProviderRegistryTest.php`, `CrossBorderGateTest.php`, `ContentStudioProviderBoundaryTest.php`, `ContentPipelineTest.php`

## Acceptance verification

### F17 — preflight before paid AgentRunner; denied must not consume or fire `module.generate`

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Provider + cross-border **before** AgentRunner on dispatch | `AgentRunnerGateway::dispatchVidJob` calls `authorizeVidJob` → `DispatchVidGenerationJob::authorize`; returns `denied` without `runAgent` when blocked | `CrossBorderGateTest` — gateway dispatch: AiTask count unchanged |
| Pipeline preflight all planned jobs before credit probe / paid dispatch | `DispatchGenerationJobs::execute` builds plan, loops `authorizeVidJob`, returns `null` on deny; only then `canAfford` and per-item `dispatchVidJob`; `module.generate` only if all `accepted()` | `ProductionCreditsTest` — forbidden foreign + missing `kling` |
| No `module.generate` / no consume when provider forbidden with positive price + balance | Early `return null` before dispatch loop | Same + asserts jobs=0, consume=0, storyboarded, no gen agent tasks |
| Missing production adapter honestly denies | `ResolveProvider` / registry → `ProviderNotConfigured` | `ProductionCreditsTest` (`kling`); `ProviderRegistryTest` |
| Allowed fake: exactly video+tts consume and transition | Full pipeline through `DispatchGenerationJobs` | `ProductionCreditsTest` — −50.0000, 2 jobs, Generating |
| Empty scenes: no generate | `$planned === []` → `null` | `ProductionCreditsTest` — no scenes |
| Retry: authorize before AgentRunner; forbidden → throw, no consume | `RetryGenerationJob::execute` — gate before status `retrying` + `dispatchVidJob` | `GenerationRetryTest` — forbidden foreign |
| Retry allowed: one consume on new task | `dispatchVidJob` with attempt 2 via same adapters | `GenerationRetryTest` — −25.0000, attempt 2 |
| Real `VideoGenAdapter`/`TtsAdapter`; no `VideoProviderPort` | Registry + contracts; Arch scan | `ProviderRegistryTest`, `ContentStudioProviderBoundaryTest` |
| TOCTOU after pay → `failed()` not silent accept | Gateway re-authorizes in `execute`; non-accepted → `ProviderDispatchOutcome::failed()` | Design + gateway lines 117–120; partial-pay risk documented in executor evidence |

Payment remains AgentRunner reserve/consume/release on task complete; pipeline `canAfford` probe still uses reserve + rollback exception pattern (not a held reservation).

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `docker compose ps` | `app`, `pgsql`, `redis` up; **queue/scheduler not running** |
| `pg_isready` (pgsql container) | accepting connections, exit **0** |
| `run-test-artisan.php tinker` | `env=testing`, `db=edufy_test`, `fs=testing`, root `/var/www/html/storage/framework/testing`, `cache/session= array`, `queue=sync`, `config_cached=false` |
| Other `pg_stat_activity` on `edufy_test` (excl. self) | **0** |
| `migrate:status` (wrapper) | exit **0**; shared test DB (migrations applied in refresh suites via `RefreshDatabase`) |

Preflight **PASS** — DB-mutating target suite allowed.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Hashes | `sha256sum -c` on 13 paths in `evidence/E09a/hashes.txt` | **0** | 13/13 OK |
| Isolation | `docker compose ps`; `pg_isready`; tinker env/db/fs; `pg_stat_activity`; `migrate:status` | **0** | see table above |
| Target suite (card E09a + ContentPipeline) | `php scripts/test-artisan.php --compact --no-tia` (6 paths) | **0** | **30 passed**, 113 assertions, seed **1789846983**, ~18.3s |
| Pint E09a PHP paths | `vendor/bin/pint --test --format=agent` (13 hashed paths) | **0** | `{"tool":"pint","result":"passed"}` |
| PHPStan E09a src (8 files from card + adapters) | `phpstan analyse …` on gateway, dispatch, retry, outcome, ResolveProvider, CrossBorderTransferGate, ProviderRegistry | **1** | file_errors **4**: `DispatchGenerationJobs.php:96` bccomp numeric-string; `:118` unreachable return; `RetryGenerationJob.php:29` cast mixed→int; `ResolveProvider.php:41` cast mixed→string — typing debt, **not F17 behavioral holes** (matches executor [E09a/phpstan-e09a.json](E09a/phpstan-e09a.json) on core 7 files + ResolveProvider) |
| Audit package | `python3 audits/2026-09-19-execution/validate.py` | **0** | 25 stages, 0 errors (after this review file exists) |

**Not run (do not treat as PASS):** Deptrac delta; full Pest; hosted CI (E17); global PHPStan.

## Findings

No **Major** or **Minor** defects for E09a acceptance (F17) on this snapshot.

| Sev | Location | Note |
|---|---|---|
| **Nit** | `DispatchGenerationJobs::canAfford` | PHPStan bccomp + dead return — pre-existing probe pattern; **deferred E16** |
| **Nit** | `RetryGenerationJob` / `ResolveProvider` | SettingsPort mixed casts — **deferred E16** |
| **Nit** | TOCTOU between batch authorize and per-job dispatch | Documented; generate suppressed if later job fails after partial consume — acceptable residual per card |
| **Nit** | `migrate:status` on shared `edufy_test` | Per-test `RefreshDatabase`; acceptance via green feature suites |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E09a.md`) | Disposition |
|---|---|
| PHPStan scoped 3–4 file_errors | **Deferred E16** — reviewer re-run confirms same categories; not introduced by F17 fix review |
| TOCTOU partial pay | **Accepted** — documented; no false `module.generate` |
| F16 synthetic script/storyboard | **Out of scope E09b** |
| Global PHPStan / Deptrac / CI | **Deferred** E16/E17 per runbook |

## Verdict

**PASS**

F17: provider/cross-border preflight runs before AgentRunner on gateway and full `DispatchGenerationJobs` pipeline; denied/missing provider with positive price and sufficient balance does not consume credits or fire `module.generate`; allowed fake and retry produce the accepted financial effects; registry stays on `VideoGenAdapter`/`TtsAdapter` without `VideoProviderPort`. Snapshot hashes match; target suite green on reviewer run. Stage **E09a** may be marked **VERIFIED**.

---

```text
Вердикт: approve
Находки:
1. [nit] PHPStan bccomp/unreachable/dead code in canAfford probe — E16, not F17 blocker.
2. [nit] PHPStan SettingsPort mixed casts (retry/settings resolve) — E16.
3. [nit] TOCTOU partial consume without module.generate — accepted residual per evidence.
Прогон инструментов: tests (ok 30 passed, exit 0, seed 1789846983); pint (ok); phpstan scoped (exit 1, 4 file_errors baseline typing); validate.py (ok); hashes 13/13
Не проверено: Deptrac delta, full Pest, hosted CI, global PHPStan
```

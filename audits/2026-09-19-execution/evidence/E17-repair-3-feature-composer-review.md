# E17-repair-3-feature — Review (Composer 2.5, review-only)

## Идентичность review

- Reviewer: **Composer 2.5** (назначение `stages.json` `review_model` для E17).
- Роль: **review-only**. Продукт, `TenantSqlGuard`, тесты **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → exit **0**); ветка `feat/edufy-core`.
- Evidence исполнителя: [E17-repair-3-feature.md](E17-repair-3-feature.md) + [E17-repair-3-feature/](E17-repair-3-feature/). Grok review: [E17-repair-3-feature-review.md](E17-repair-3-feature-review.md) (**PASS**, не переписывался).
- **Verdict утверждений исполнителя (Feature 0 failed, F-matrix 0 failed, guard unchanged): PASS.**
- **Verdict этапа E17: IN_PROGRESS, не VERIFIED.** Слой repair-3-feature: оба review **PASS**; hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → пусто). [final-report.md](final-report.md) остаётся **PARTIAL** до полной матрицы FINAL-VERIFICATION и CI policy.
- REOPENED owners **не** снимались (E10, E13a–E13d, E14a–E14b, E15, E16).

## Isolation / snapshot (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `git rev-parse HEAD` | `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS (= handoff + [preflight.txt](E17-repair-3-feature/preflight.txt) L5–6) |
| Producer ancestor | `8af4a433…` → HEAD, exit 0 | PASS |
| TenantSqlGuard vs producer | `git diff 8af4a433… -- Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php` → **0** байт | PASS |
| TenantSqlGuard vs HEAD | `git diff HEAD -- …/TenantSqlGuard.php` → **0** байт | PASS |
| TenantSqlGuard sha256 | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | **CONFIRMED** (`sha256sum` на рабочем дереве) |
| EnsureTaskPartitions sha256 | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` | **CONFIRMED** |
| AiCoreSchemaTest sha256 | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` | **CONFIRMED** |
| Preflight isolation | [preflight.txt](E17-repair-3-feature/preflight.txt): docker healthy, `edufy_test` exclusive **0**, wrapper `env=testing` `db=edufy_test` | PASS (лог исполнителя; reviewer не перегонял suite) |
| Hosted CI | `gh pr list --head feat/edufy-core` → **0** PR | **NOT_RUN** |

## Утверждения исполнителя vs независимая проверка

| Утверждение | Источник | Reviewer | Итог |
|---|---|---|---|
| Feature: EXIT **1**, **0 failed**, 1 risky, **1348 passed**, 5275 assertions, 718.26s, seed **1789977934** | [suite-feature.txt](E17-repair-3-feature/suite-feature.txt) | `tail` + `rg FAILED` → **нет** совпадений; итог `Tests: 1 risky, 1348 passed`; `EXIT:1` | **CONFIRMED** |
| F-matrix 71 path: EXIT **1**, **0 failed**, 1 risky, **471 passed**, 1830 assertions, 135.55s, seed **1789979226** | [f-matrix.txt](E17-repair-3-feature/f-matrix.txt) | `wc -l` [E17/f-matrix-files.txt](E17/f-matrix-files.txt) → **71**; `rg FAILED` → **нет**; tail совпадает; `EXIT:1` | **CONFIRMED** |
| Risky = `Tests\Feature\Analytics\SourceContractsTest` (no assertions) | оба лога | Оба: `RISKY … SourceContractsTest` / «This test did not perform any assertions» | **CONFIRMED** (E11 baseline) |
| EXIT 1 ≠ test failures | `phpunit.xml` | `failOnRisky="true"` (L7) | **CONFIRMED** — process non-green, **counts 0 failed** |
| Guard unchanged | handoff hashes | sha256 + diff **0** байт vs producer и HEAD | **CONFIRMED** |
| Clock-fix hashes held | handoff | Три sha256 на дереве reviewer = ожидание | **CONFIRMED** |
| До clock-fix 18 failed (W38) | handoff narrative | Не перепроверялся в этой сессии | **ACCEPTED** (цепочка evidence) |

Сверка с Grok review ([E17-repair-3-feature-review.md](E17-repair-3-feature-review.md)): те же HEAD/hashes/counts; расхождений **нет**.

## Process exit vs failure counts (явно)

| Прогон | Process exit | PHPUnit failed | Risky | Passed | Seed | Process-green? | DoD «0 failed»? |
|---|---:|---:|---:|---:|---:|---|---|
| Feature full | **1** | **0** | 1 | 1348 | 1789977934 | **Нет** (`failOnRisky`) | **Да** |
| F-matrix (71 files) | **1** | **0** | 1 | 471 | 1789979226 | **Нет** | **Да** |

Не маскировать EXIT **1** как «зелёный процесс»; для E17-repair-3-feature acceptance по counts — **0 failed**, risky E11 — известный baseline.

## Target checks (scope этого review)

| Проверка | Метод | Итог |
|---|---|---|
| Feature full recapture claims | Разбор лога + HEAD/hashes | **PASS** |
| F-matrix recapture claims | Разбор лога + 71 paths | **PASS** |
| TenantSqlGuard | bytes + sha256 | **PASS** |
| Independent re-run suites | Не выполнялся (review-only; нет FAIL findings) | N/A |
| Grok cross-review | [E17-repair-3-feature-review.md](E17-repair-3-feature-review.md) | **PASS** (согласован) |
| E17 VERIFIED | Policy: final-report + gates + CI | **Запрещено** |

## Findings

- **Major:** нет.
- **Minor:** нет новых относительно известного risky `SourceContractsTest`.
- **BLOCKED:** нет.

## Next

1. Обновить [final-report.md](final-report.md) на этом snapshot (Feature/F-matrix **0 failed**, новые seeds/logs) и пройти оставшиеся обязательные gates FINAL-VERIFICATION (Unit/Arch/static/concurrency, F01–F19 пересчёт).
2. Hosted CI остаётся **NOT_RUN** до PR на `feat/edufy-core`.
3. E17 остаётся **IN_PROGRESS**; **VERIFIED** не ставить без полной матрицы и CI policy.

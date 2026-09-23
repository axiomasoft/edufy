# E17-repair-3-feature — Review (Grok 4.6 · high, review-only)

## Идентичность review

- Reviewer: **Grok 4.6 · high** (полный Feature + F-matrix recapture на snapshot HEAD `8f2ac44`).
- Роль: **review-only**. Продукт, TenantSqlGuard, тесты **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → exit **0**); ветка `feat/edufy-core`.
- Evidence исполнителя: [E17-repair-3-feature.md](E17-repair-3-feature.md) + [E17-repair-3-feature/](E17-repair-3-feature/). Handoff не переписывался.
- **Verdict утверждений исполнителя (Feature 0 failed, F-matrix 0 failed, guard unchanged): PASS.**
- **Verdict этапа E17: IN_PROGRESS, не VERIFIED.** Нужен **Composer 2.5** review на том же snapshot (`evidence/E17-repair-3-feature-composer-review.md`). Hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → пусто).
- REOPENED owners **не** снимались (E10, E13a–E13d, E14a–E14b, E15, E16).

## Isolation / snapshot (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `git rev-parse HEAD` | `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS (= handoff + [preflight.txt](E17-repair-3-feature/preflight.txt)) |
| Producer ancestor | `8af4a433d8dc184d9deaf2128570882c71b85e85` → HEAD, exit 0 | PASS |
| TenantSqlGuard vs producer | `git diff 8af4a433… -- TenantSqlGuard.php` → **0 байт** | PASS (не ослаблен с product producer) |
| TenantSqlGuard vs HEAD | `git diff HEAD -- TenantSqlGuard.php` → **0 байт** | PASS |
| TenantSqlGuard sha256 | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | **CONFIRMED** (independent `sha256sum`) |
| EnsureTaskPartitions sha256 | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` | **CONFIRMED** |
| AiCoreSchemaTest sha256 | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` | **CONFIRMED** |
| Preflight isolation | [preflight.txt](E17-repair-3-feature/preflight.txt): docker healthy, `edufy_test` exclusive **0**, wrapper `env=testing` `db=edufy_test` | PASS (лог исполнителя; reviewer не перегонял suite) |
| Hosted CI | `gh pr list --head feat/edufy-core` → **0** PR | **NOT_RUN** |

## Утверждения исполнителя vs независимая проверка

| Утверждение | Источник | Reviewer | Итог |
|---|---|---|---|
| Feature: process EXIT **1**, **0 failed**, 1 risky, **1348 passed**, 5275 assertions, 718.26s, seed **1789977934** | [suite-feature.txt](E17-repair-3-feature/suite-feature.txt) | Tail лога: единственный итог `Tests: 1 risky, 1348 passed`; `EXIT:1`; в файле **нет** строк `FAILED` | **CONFIRMED** |
| F-matrix 71 path: EXIT **1**, **0 failed**, 1 risky, **471 passed**, 1830 assertions, 135.55s, seed **1789979226** | [f-matrix.txt](E17-repair-3-feature/f-matrix.txt) | `wc -l` [E17/f-matrix-files.txt](E17/f-matrix-files.txt) → **71**; tail лога совпадает; `EXIT:1`; **нет** `FAILED` | **CONFIRMED** |
| Risky = `Tests\Feature\Analytics\SourceContractsTest` (no assertions) | оба лога | Оба лога: `RISKY … SourceContractsTest` / «This test did not perform any assertions» | **CONFIRMED** (E11 baseline) |
| EXIT 1 ≠ test failures | `phpunit.xml` | `failOnRisky="true"` (grep repo) | **CONFIRMED** — process non-green, **counts 0 failed** |
| Guard unchanged | handoff hashes | sha256 + diff 0 байт vs producer и HEAD | **CONFIRMED** |
| Clock-fix hashes held | handoff | Те же три sha256 на рабочем дереве | **CONFIRMED** |
| До clock-fix было 18 failed (W38 partitions) | handoff narrative | Не перепроверялся полный прогон до фикса в этой сессии; prior handoff review **PASS** на ту семью | **ACCEPTED** (цепочка evidence) |

## Process exit vs failure counts (явно)

| Прогон | Process exit | PHPUnit failed | Risky | Passed | Seed | Process-green? | DoD «0 failed»? |
|---|---:|---:|---:|---:|---:|---|---|
| Feature full | **1** | **0** | 1 | 1348 | 1789977934 | **Нет** (`failOnRisky`) | **Да** |
| F-matrix (71 files) | **1** | **0** | 1 | 471 | 1789979226 | **Нет** | **Да** |

Не маскировать EXIT **1** как «зелёный процесс»; для E17-repair-3-feature acceptance по counts — **0 failed**, risky E11 — известный baseline.

## Target checks (scope этого review)

| Проверка | Метод | Итог |
|---|---|---|
| Feature full recapture | Разбор [suite-feature.txt](E17-repair-3-feature/suite-feature.txt) + HEAD/hashes | **PASS** (claims) |
| F-matrix recapture | Разбор [f-matrix.txt](E17-repair-3-feature/f-matrix.txt) + 71 paths | **PASS** (claims) |
| TenantSqlGuard | bytes + sha256 | **PASS** |
| Independent re-run suites | Не выполнялся (review-only; нет FAIL findings) | N/A |
| Composer 2.5 cross-review | — | **PENDING** |
| E17 VERIFIED | Policy: оба review + CI | **Запрещено** в этой сессии |

## Findings

- **Major:** нет.
- **Minor:** нет новых относительно известного risky `SourceContractsTest`.
- **BLOCKED:** нет.

## Next

1. **Composer 2.5** review-only на том же HEAD + hashes → `evidence/E17-repair-3-feature-composer-review.md`.
2. Hosted CI остаётся **NOT_RUN** до PR на `feat/edufy-core`.
3. E17 остаётся **IN_PROGRESS**; `final-report.md` не переводить в VERIFIED без полной матрицы FINAL-VERIFICATION и CI policy.

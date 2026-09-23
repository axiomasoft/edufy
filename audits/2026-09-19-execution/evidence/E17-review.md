# E17 — Review (Composer 2.5 · default)

## Идентичность review

- Reviewer (назначение): **Composer 2.5 · default**
- Reviewer (фактическая сессия): 2026-09-20T17:26Z — независимая перепроверка evidence/code/logs; продукт и тесты **не менялись**
- Проверенный HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (working tree грязный: P16.12 + plan artifacts — без stash/reset)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85`
- Evidence исполнителя: [E17.md](E17.md), [final-report.md](final-report.md)
- Verdict review: **PASS** (утверждения Grok подтверждены независимо)
- Verdict этапа E17: **FAIL acceptance** — E17 остаётся **IN_PROGRESS**, **не VERIFIED** (красные F/Feature, hosted CI NOT_RUN)

## Snapshot

| Поле | Значение |
|---|---|
| HEAD | `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (совпадает с [E17/git-status.txt](E17/git-status.txt)) |
| Producer | `8af4a43` |
| Dirty | P16.12 ports/MODULE_MAP/AST + D249/journal-exceptions + audit evidence |
| Изменений reviewer | нет (audit-only) |

## Isolation preflight (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| HEAD | `8f2ac44…` | PASS |
| Wrapper DB | `edufy_test` через `run-test-artisan.php tinker` | PASS |
| Docker app/pgsql | healthy (как в [E17/preflight.txt](E17/preflight.txt)) | PASS (не полный повтор ps) |

Полный preflight Grok не дублировался; критичные поля snapshot совпадают.

## Target checks (независимые и held)

| Проверка | Exit | Итог | Примечание |
|---|---:|---|---|
| Arch `--testsuite=Arch` | **0** | **PASS** | 70 passed / 1293 assertions, seed **1789925165** (reviewer rerun) |
| F-matrix (held Grok) | **2** | **FAIL** | 46 failed, 1 risky, 425 passed — сверено с [E17/f-matrix.txt](E17/f-matrix.txt):858 |
| Feature full (held) | **1** | **FAIL** | FatalException LegalPublicationGate |
| Feature excl. ModulePublication (held) | **2** | **FAIL** | 129 failed / 1209 passed, seed 1789924141 |
| Unit (held) | **0** | **PASS** | [E17/suite-unit.txt](E17/suite-unit.txt) |
| F11 concurrency (held) | **0** | **PASS** | [E17/f11-concurrency.log](E17/f11-concurrency.log) |
| Pint / Deptrac / PHPStan (held) | **0** | **PASS** | [E17/pint.json](E17/pint.json), [deptrac-summary.json](E17/deptrac-summary.json), [phpstan.txt](E17/phpstan.txt) |
| plan-lint `--gate all` (held) | **0** | **PASS** | 0 ERROR / 2 WARN P0 — [E17/plan-lint-gate-all.txt](E17/plan-lint-gate-all.txt) |
| Hosted CI | — | **NOT_RUN** | как в final-report |

## Код и логи — корневые дефекты (независимо)

1. **E15 / TenantSqlGuard** — в `TenantSqlGuard.php:295–296` запрет `\b(or|union|with)\b` на школьных носителях; в f-matrix **78** вхождений текста «Неоднозначный школьный SQL» (Grok ~61 failed tests — согласовано по семейству). Owner **E15** — корректно.
2. **E16 / HomeworkIntegrityScanAdapter** — `brokenAiConfirmedMarkIds()` использует `from('jrn_marks as mark')` + `orWhereNotExists` (`Modules/Journal/src/Infrastructure/Ai/HomeworkIntegrityScanAdapter.php`:31–44); это триггерит OR-guard и alias/school_id predicate на `"jrn_marks"."school_id"` вместо `mark`. Owner **E16** — корректно.
3. **E16 / DenyByDefaultTest** — grep `MessengerPort|Chatom` ловит `ChatomPackage` в `ModuleTreeConsistency::SHARED_LAYERS` (`Modules/Platform/src/Application/Registry/ModuleTreeConsistency.php`:21); падение `expect($count)->toBe(0)` при count **1** (`tests/Feature/Messenger/DenyByDefaultTest.php`:76–86). Это не MessengerPort leak; owner **E16** (тест/allowlist grep) — корректно.
4. **E13c / LegalPublicationGate** — `LegalPublicationGateImpl::isCleared(string $kbEntryId)` vs тесты, передающие `KbEntry` ([suite-feature-excl-publication.txt](E17/suite-feature-excl-publication.txt)). Owner **E13c** — корректно.
5. **E10 / ActivateEnrollmentTest** — leftover count после exception (held log final-report) — не перепроверялся отдельным rerun; attribution Grok принят по f-matrix/suite logs.

## Grok-авторские этапы (выборочно, на этом snapshot)

| Этап | Reviewer verdict | Основание |
|---|---|---|
| E02 | **HOLD prior VERIFIED** | Регрессии не переписывали E02 evidence; новые падения не атрибутированы E02 |
| E06 | **HOLD** | Billing card tests не в 46 f-matrix failed (final-report F05) |
| E07 | **HOLD** | Journal/homework failures → E15/E16, не отмена E07 closure |
| E08 | **HOLD** | Messenger gate tests вне grep-false-positive семейства; F07/F09 PASS |
| E09a | **HOLD** | Arch/registry зелёный |
| E13b | **REOPENED transit** | Зависит от E13c publication contract |
| E13d | **HOLD partial** | Deptrac 0; documented remaining Government seams |
| E14a | **REOPENED transit** | F04/F14 homework+AI paths red через tenant/adapter |

Исторические `evidence/E*.md` не переписывались; E17 final-report REOPENED таблица **подтверждена**.

## F01–F19 / S/Q / Q01–Q03

Согласовано с [final-report.md](final-report.md) без расхождений по строкам, которые reviewer перечитал в коде и логах:

- Major FAIL: F01 (grep), F02, F04, F06, F10, F14, F15; S03, S06; Q02 runtime FAIL при static PASS
- PASS/PARTIAL как в final-report
- P9.2 / P13.3 — **Not started** (не Done)

## Правки reviewer в этой сессии

- Продукт, тесты, plan journal bytes — **не менялись**
- Добавлен только этот файл и обновления handoff (progress/CONTINUATION/NEXT-SESSION/E17.md/final-report)

## Замечания

1. Invalid JUnit run (www-data permission) — корректно исключён из gates (E17.md).
2. PHPStan на snapshot — result cache (~1.1s); cold run не повторялся.
3. «Неоднозначный SQL» count в логе > count failed tests — ожидаемо (несколько assert/повторов на тест).
4. **VERIFIED E17 нельзя** до зелёного F-matrix + полного Feature без fatal + hosted CI + repair REOPENED owners.

## Вердикт

**Review PASS** — независимый reviewer подтверждает качество и точность E17 Grok evidence на snapshot `8f2ac44` / producer `8af4a43`.

**E17 acceptance FAIL** — этап остаётся **IN_PROGRESS**; финальная приёмка **PARTIAL** до ремонта E15/E16/E10/E13c и повторных gates.

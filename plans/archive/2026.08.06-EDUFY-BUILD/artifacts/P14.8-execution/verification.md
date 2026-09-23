# P14.8 execution verification

**Item:** P14.8 — инварианты 60 и 68–73, retention/erasure интерактивного контура, приёмочный сценарий
**Date:** 2026-09-22
**Executor:** grok-4.7 / frontier/high. Маршрут снят с `~/.cursor/cli-config.json` (`provider-config`, `cursor-cli-config-v1`), thread `f016a0d2-cb9d-422e-a727-2546db9eeb15`. Требуемый маршрут implementation/high; фактический frontier/high — overshoot.
**DB:** `edufy_test`
**D250:** применены строки матрицы P14.8: полный discovered Feature, сквозной сценарий на fake drivers, strict Arch/Deptrac/PHPStan. Класс свидетельства назван ниже.

## Evidence class

`real` для логики контура на фейковых драйверах: старт, потолок `library_assist`, kb-инъекция, сократ-гейт, кризисное событие, деградация в `audio_only` при пустой библиотеке, одна `ai_tasks` запись и вызов `CreditGate`.
`synthetic` для медиа-ступеней выше `library_assist` и для реального провайдера голоса: avatar/hybrid в приёмке не исполнялись, голосового драйвера нет.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `php scripts/test-artisan.php --testsuite=Feature --filter=AiCoreInvariants` | **53 passed** (117 assertions), seed `1790079573`, exit 0. Из них 14 новых: позитив и негатив на инвариантах 60, 68, 69, 70, 71, 72, 73 |
| `php scripts/test-artisan.php --testsuite=Feature --filter=InteractiveRetention` | **4 passed** (29 assertions), seed `1790079634`, exit 0 |
| `php scripts/test-artisan.php --testsuite=Feature --filter=InteractiveEndToEnd` | **1 passed** (13 assertions), seed `1790079660`, exit 0 |
| `php scripts/test-artisan.php --testsuite=Arch` | **74 passed** (1326 assertions), seed `1790079820`, exit 0 |
| `vendor/bin/deptrac analyse --fail-on-uncovered` | Violations 0, Uncovered 0, Errors 0 |
| `vendor/bin/phpstan analyse` по исходникам P14.8 | errors 0 |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |
| `php scripts/test-artisan.php --testsuite=Feature` | **1515 passed** (5883 assertions), 1 risky до правки `SourceContractsTest`, seed `1790082019`, exit 2 |
| `php scripts/test-artisan.php tests/Feature/Analytics/SourceContractsTest.php` | **4 passed** (6 assertions), seed `1790084344`, exit 0. Единственный risky полного прогона закрыт утверждением, что `CreditLedgerQuery` вызван |

## Эскалация в enforcement-реестр

Реестр P0.11 по-прежнему покрывает только номера 74–102. Механизмы 60 и 68–73 в нём не названы. Адресат правки реестра — P0.11.

1. Инв. 60 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: трёхплечевой сократ-гейт P14.2 (промпт-контракт, output-детектор, `ai:eval:tutor`); адресат правки реестра — P0.11.
2. Инв. 68 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: топология `MediaModeMachine`, аудио — единственное дно лестницы; адресат правки реестра — P0.11.
3. Инв. 69 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: закрытая медиа-сессия несёт `ai_task_id` агента `tutor_realtime_media`; адресат правки реестра — P0.11.
4. Инв. 70 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: `SocraticOutputGuard` на `CloseSession` и `RecordVlmResult` без ветки по медиа-режиму; адресат правки реестра — P0.11.
5. Инв. 71 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: рёбра лестницы только на соседний ранг, чужое ребро отклоняет `StateMachinePort`; адресат правки реестра — P0.11.
6. Инв. 72 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: `ResolveConsentCeiling` до варианта и сети, сессия выше потолка без `ai_video_biometric` видна детектору; адресат правки реестра — P0.11.
7. Инв. 73 — механизм в enforcement-реестре отсутствует (реестр покрывает 74–102), закрыт средством фазы: в `Application/Interactive` нет вызова генерации видеоряда; адресат правки реестра — P0.11.

## Retention и erasure

Пол `privacy.ai_session_retention_days` / `privacy.ai_vlm_result_retention_days` до вердикта P0.13 равен 0: джоб выполняется и не удаляет строки. Ненулевое окно удаляет только просроченное. `ai_crisis_events` оставлен на политике P8.6. `ai_cross_border_recipients` и `ai_cross_border_notifications` удерживаются, основание D150. Erasure обнуляет `attention_avg` и стенограммные производные VLM и сохраняет строку `ai_tasks` с `credits_cost`. Периметр изоляции содержит `AiSession` и `AiVlmResult` явным списком.

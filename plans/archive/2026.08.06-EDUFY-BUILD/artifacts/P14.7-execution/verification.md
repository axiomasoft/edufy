# P14.7 execution verification

**Item:** P14.7 — урочный источник кризис-детекции и guardrails ребёнка
**Date:** 2026-09-22
**Parent HEAD:** `f53b40f817a8b2c28fd27640d583c4026dc923dc`
**Executor:** grok-4.7 / frontier/high. Маршрут снят с `~/.cursor/cli-config.json` (`provider-config`, `cursor-cli-config-v1`), thread `28ef97d2-022b-4fa8-81c6-ed0f10c7cff7`.
**DB:** `edufy_test`
**Evidence class:** `real` для интерактивного источника `ai_session`.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `php scripts/test-artisan.php --testsuite=Feature --filter=CrisisForkOrder` | **4 passed** (21 assertions), seed `1790077409`, exit 0 |
| `php scripts/test-artisan.php --testsuite=Feature --filter=OutputSafetyFilter` | **1 passed** (7 assertions), seed `1790077415`, exit 0 |
| `php scripts/test-artisan.php --testsuite=Feature --filter=CrisisReadAudit` | **3 passed** (16 assertions), seed `1790077420`, exit 0 |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |
| `vendor/bin/deptrac analyse --fail-on-uncovered` | Violations 0, Uncovered 0, Errors 0 |
| `vendor/bin/phpstan analyse` по исходникам P14.7 | errors 0 |

## Приёмка

| Требование | Evidence |
|:--|:--|
| (а) событие до ответа | журнал вызовов `crisis`, затем `answer`; то же, если генерация бросает исключение |
| (б) без консента и после отзыва | `personal_data` отсутствует, затем `granted=false`; события 1 и 2 |
| (в) фрагмент | окно «предыдущая реплика + триггер», длина ≤ 240, чужая реплика не входит |
| (г) один прогон классификатора | `invocations()=1`, refusal-шаблон и событие `output_filter` |
| (д) read-аудит | событие, фрагмент и очередь ревью (`basis=review_queue`) |
| (е) единственный write-путь | запись только через `CrisisReporter`; `CrisisContourTest` зелёный |

## Носитель

`source_type=ai_session`. Ограничение P8.5 `ai_crisis_events_source_xor` не позволяет одновременно заполнить `source_id` и `source_ref`. Сессия пишется в `ai_session_id`, реплика — в `source_ref`. Уведомление остаётся категорией `crisis` через `CrisisDetected` и реестр P5.3, без отдельной рассылки.

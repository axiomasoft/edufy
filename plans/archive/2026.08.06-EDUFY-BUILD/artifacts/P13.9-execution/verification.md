# P13.9 execution verification

**Item:** P13.9 — live-сессии: guard санкций, обязательная запись, консент на листинг, retention и носитель уничтожения  
**Date:** 2026-09-22  
**Parent HEAD:** `4e0b71508fb2a597054f1a0abbccc905ab7c21df`  
**Executor:** grok-4.7. Владелец 2026-09-22 принял эту модель для пункта. Адаптер маршрута Cursor маршрут не засвидетельствовал (`ROUTE_LAUNCH_UNAVAILABLE`: процесс `cursor-agent` без `--model`/`--workspace`/`task:`).  
**DB:** `edufy_test`

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `make test ARGS="tests/Feature/Marketplace/LiveSessionGuardTest.php tests/Feature/Marketplace/LiveRecordingRetentionTest.php tests/Architecture/MarketplaceBiometricBoundaryTest.php"` | **16 passed** (31 assertions), seed `1790069926`, exit 0 |
| негатив-ритуал: сняты плечо санкции и `assertCanComplete`, затем те же два теста | **2 failed**, seed `1790069974`. (а) старт при санкции не бросил `LogicException`. (г) `completed` без файла не бросил `LogicException`. Файлы возвращены по md5 |
| `rg att_retention_days Modules/Marketplace/src` | **0** |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |
| `make composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | Violations 0, Uncovered 0, Errors 0 |
| `vendor/bin/pint --dirty` | passed |

## D250 (строка P13.8–P13.9)

| Требование | Evidence |
|:--|:--|
| Guard до сети и записи | `StartLiveSession` проверяет провайдера до транзакции; санкция, verified, консент и неснимаемая запись — до смены статуса |
| Идемпотентность записи | повторный `CompleteLiveSession` с тем же `recording_file_id` не создаёт второй переход; повторный purge не создаёт вторую строку уничтожения |
| Два соединения | peer держит `pg_advisory_xact_lock` на `mkt_live_session:{id}`; старт получает `QueryException` по `lock_timeout` |
| Историческая граница участников | refund (`course.refund`, actor system) снимает несовершеннолетнего из состава; `recording_required=false` после этого стартует |
| Поздняя покупка | несовершеннолетний, купивший после schedule без записи, блокирует старт |
| Files | `recording_file_id` → `att_files`; `AttachableRegistry` на `MktLiveSession` |
| Консент | участие скоупится на листинг; `marketplace_live_recording_distribution` по умолчанию отсутствует |

Пол P0.13 не назначен: ключ `privacy.mkt_live_recording_retention_days` отвергает 0 как бессрочность, пол остаётся 0.

## Негатив-ритуал

| Механизм | Результат снятия |
|:--|:--|
| (а) второе плечо санкции в `LiveSessionGuard::assertCanStart` | тест F-85 красный, seed `1790069974` |
| (г) `assertCanComplete` в `CompleteLiveSession` | тест F-96 красный, seed `1790069974` |

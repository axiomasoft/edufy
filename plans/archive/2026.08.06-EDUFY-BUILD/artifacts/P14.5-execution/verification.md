# P14.5 execution verification

**Item:** P14.5 — правовой контур: консент-лестница, инв. 72, машинная граница, вердикт по своему контуру  
**Date:** 2026-09-22  
**Parent HEAD:** `4e0b71508fb2a597054f1a0abbccc905ab7c21df`  
**Executor:** grok-4.7. Адаптер маршрута Cursor маршрут не засвидетельствовал (`ROUTE_LAUNCH_UNAVAILABLE`: процесс `cursor-agent` без `--model`/`--workspace`/`task:`). Владелец явно запустил `run-items: task:plan-run 2026.08.06-EDUFY-BUILD P14.5` в этой сессии; та же модель уже была принята для frontier-пункта P13.9.  
**DB:** `edufy_test`

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `make test ARGS="tests/Feature/AiCore/Interactive/ConsentCeilingTest.php tests/Feature/AiCore/Interactive/ProviderIdentificationRejectionTest.php tests/Arch/AiCoreBiometricBoundaryTest.php tests/Feature/AiCore/Interactive/MediaLadderTest.php tests/Feature/AiCore/Interactive/SessionLifecycleTest.php tests/Feature/ContentStudio/ProviderRegistryTest.php tests/Feature/AiCore/Voice/DictationFlowTest.php Modules/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php"` | **41 passed** (161 assertions), seed `1790071731`, exit 0 |
| негатив-ритуал: в `VoiceSessionRequest::hostContext()` добавлен ключ `transcript`, затем arch-тест границы | **1 failed**, seed `1790071635`. Нарушение `VoiceSessionRequest.php:transcript`. Ключ снят |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |
| `make composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | Violations 0, Uncovered 0, Errors 0 |
| `php vendor/bin/pint --dirty` | fixed, затем повторный прогон чистый по затронутым файлам |
| `php vendor/bin/phpstan analyse` по изменённым исходникам P14.5 | errors 0 |

## Приёмка

| Требование | Evidence |
|:--|:--|
| Старт без базового согласия отклонён | `ConsentCeilingTest` — сессия не создаётся |
| Старт без `ai_video_biometric` | потолок `library_assist` при `default_variant=hybrid` |
| Отзыв в активной сессии | та же сессия опускается до `library_assist` |
| Arch-граница | докблок называет 300–700 тыс. ₽, 15–20 млн ₽, 1–2 млн ₽ и ст. 15 572-ФЗ; payload-скан краснеет на `transcript` |
| Схема | колонок embedding/template/vector нет |
| Идентификация и клонирование | регистрация `performs_identification=true`, незадекларированного признака и `supports_voice_cloning=true` отклонена |
| Возрастной порог | `writerIsAuthorized` принимает порог параметром; при `null` пишет только не-ученик. Число 14 в условии не зашито |

Собственный контур идентификации не строится. Формулировка «липсинк аватара — биометрия» в коде не используется: потолок инв. 72 — продуктовый предел режимов выше `library_assist` и основание обработки по ст. 9 152-ФЗ. `ai_video_biometric` читается как платформенный тип (`school_id` null).

## D250 (строка P14.5–P14.7)

| Требование | Evidence |
|:--|:--|
| Guard до эффекта | базовое согласие проверяется в `InteractiveConsentGate` до создания сессии; потолок читается до выбора стартового режима |
| Owner port | согласие читается через `Identity\Contracts\ConsentService`; школы ученика — через `SchoolMembershipReader` |
| Немедленный отзыв | `ConsentCeilingRelay` вызывает `enforceActive` на отзыве `ai_video_biometric` |
| Реальная регистрация | `ContentProviderBootstrap` регистрирует адаптеры с `performsIdentification: false`; `true` и пропуск признака отклоняются на `registerVideo`/`registerTts` |

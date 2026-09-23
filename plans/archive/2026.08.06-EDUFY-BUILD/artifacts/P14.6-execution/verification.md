# P14.6 execution verification

**Item:** P14.6 — трансграничный контур оператора  
**Date:** 2026-09-22  
**Parent HEAD:** `4e0b71508fb2a597054f1a0abbccc905ab7c21df`  
**Executor:** grok-4.7 / frontier/high. Маршрут снят с `~/.cursor/cli-config.json` (`provider-config`, `cursor-cli-config-v1`), thread `9b7aedc9-c13a-40dc-bdc6-5b7a97f0cc5a`.  
**DB:** `edufy_test`

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `docker compose exec app php scripts/test-artisan.php tests/Feature/AiCore/Compliance/CrossBorderGateTest.php tests/Feature/AiCore/Compliance/LocalizationOrderTest.php` | **14 passed** (34 assertions), seed `1790075170`, exit 0 |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |
| `vendor/bin/deptrac analyse --fail-on-uncovered` | Violations 0, Uncovered 0, Errors 0 |
| `vendor/bin/pint` по файлам P14.6 | passed |
| `vendor/bin/phpstan analyse` по исходникам P14.6 | errors 0 |

## Приёмка

| Требование | Evidence |
|:--|:--|
| (а) foreign без получателя | `CrossBorderGateTest` — `missing_recipient` |
| (б) получатель без уведомления | `missing_notification` |
| (в) non_adequate, уведомление за день до asOf | `review_window_open` |
| (г) срок истёк, verdict restricted | `verdict_blocks_transfer` |
| (д) нет DPA с запретом обучения | `dpa_does_not_prohibit_training` |
| (е) non_adequate без согласия представителя | `missing_cross_border_consent` |
| (ж) полный комплект, ключ выключен | `interactive_cross_border_switch_off` |
| Позитивный путь | вызов проходит, `ai:cross-border:report` содержит `2026-08-01` и `ст. 12 152-ФЗ` |
| 10 рабочих дней | подача `2026-04-27` → дедлайн `2026-05-13`, не +10 и не +14 календарных |
| Локализация | запись `ai_primary_collections` предшествует `InteractiveTransferPort::invoke` |
| Рубильник школ | ключ школы A не открывает школу B |

Календарь: ТК РФ ст. 112 и постановление Правительства РФ от 24.09.2025 № 1466. Год вне постановления не приближается. Адекватность читается в момент вызова и не выводится из участия в Конвенции СЕ.

## D250 (строка P14.5–P14.7)

| Требование | Evidence |
|:--|:--|
| Unknown residency = deny | неизвестный адаптер → `unknown_residency` |
| Guard до сети | `DispatchInteractiveTransfer` пишет сбор, затем гейт, затем порт; отказ порт не вызывает |
| Согласие через owner port | `Identity\Contracts\ConsentService`, тип `cross_border_transfer`, актор не ученик |
| Не кэшировать школу | отдельный `resolve` ключа на школу; A allow / B deny в одном прогоне |

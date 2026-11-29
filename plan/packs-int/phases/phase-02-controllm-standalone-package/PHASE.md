# Фаза 2 — Создание самостоятельного пакета `ControLLM` (`/home/vostrikov/projects/packages/controllm`)

**Цель фазы:** создать отдельный переиспользуемый Packman `0.1.2`-репозиторий **`axiomasoft/controllm`** для единого учёта трат токенов/модальностей ИИ, расчёта реальной себестоимости провайдеров (COGS) и детерминированной конвертации в **универсальные кредиты** (`numeric(38,0)` / `bcmath`, `0 float`), с полной совместимостью с **Agelto** (`PricingSnapshot`, `ProviderUsage`, `FinancialAmount`, `AgentHubReceiptPolicy`, `ReceiptStore`, `settleLocked`) и durable intent-first протоколом восстановления после падений.

> **Важная граница DAG (закрытие P0-BLOCKER аудита):** опциональный пакет-мост **`axiomasoft/controllm-tariffler`** (канонический путь **`packages/tariffler`**, НЕ `packages/tariffler-bridge`; реализующий `Tariffler\Quotas\Contracts\MeterDefinition`, consumer `["commerce"]`) **НЕ строится и НЕ пинуется в Фазе 2**, поскольку `tariffler` Core и `tariffler-E3.1` Quotas объединяются в единый PHP 8.6 SHA в **`P4.1`**. Мост вынесен в самостоятельную задачу **`P4.6` (`P4.6-controllm-tariffler-bridge-package.md`)** сразу после `P4.1`/`P4.2`! В Фазе 2 у `controllm` **нулевая** зависимость от `tariffler`, что гарантирует 100% чистую установку на PHP 8.6 без `--ignore-platform-reqs`.

**Опорные материалы:**
- [specs/03-controllm-standalone-package.md](../../specs/03-controllm-standalone-package.md)
- [examples/manifests/controllm-packman.json](../../examples/manifests/controllm-packman.json) *(эталон валидного `packman.json` под схему Packman `0.1.2`)*
- [examples/php/controllm_rate_card_and_converter.php](../../examples/php/controllm_rate_card_and_converter.php)
- [examples/migrations/controllm_0001_rate_cards_and_metering.sql](../../examples/migrations/controllm_0001_rate_cards_and_metering.sql)
- [examples/contracts/controllm_rate_card.v1.schema.json](../../examples/contracts/controllm_rate_card.v1.schema.json)
- [examples/contracts/controllm_usage_receipt.v1.schema.json](../../examples/contracts/controllm_usage_receipt.v1.schema.json)
- [examples/config/controllm.edufy.php](../../examples/config/controllm.edufy.php)

---

## Состав и порядок подзадач Фазы 2

| Подзадача | Файл | Целевые репозитории | Исполнитель (`codex`) | Effort | Независимый ревьюер | Зависимости | Покрытие |
|---|---|---|---|---|---|---|---|
| **P2.1** | [P2.1-controllm-workspace-and-contracts.md](P2.1-controllm-workspace-and-contracts.md) | `controllm` *(NEW)* | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) | `P0.3`, `P0.4` | **`S7`**, **`S8`**, Packman `0.1.2` schema, `CanonicalJson` |
| **P2.2** | [P2.2-controllm-conversion-clamping-and-normalizers.md](P2.2-controllm-conversion-clamping-and-normalizers.md) | `controllm` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P2.1` | **`S8`**, `E2E-11`, `E2E-18`, 3 conversion modes, joint clamping, 7 normalizers |
| **P2.3** | [P2.3-controllm-ledger-reconciliation-and-analytics.md](P2.3-controllm-ledger-reconciliation-and-analytics.md) | `controllm` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P2.2` | **`S7`**, **`S9`**, **`S10`**, **`S21`**, durable intent-first protocol, `VerifiedReceipt`, PG 19 |
| **P2.4** | [P2.4-controllm-agelto-legacy-compat-and-replay.md](P2.4-controllm-agelto-legacy-compat-and-replay.md) | `controllm` + `edufy` *(только пин)* | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P2.3` | **`E2E-18`**, Agelto legacy codecs, `ReceiptStore`, `settleLocked` parity, crash-replay drills |

---

## Гейт выхода Фазы 2

Все логи прогонов сохраняются в `/home/vostrikov/projects/edufy/storage/hybrid/packs-int/phase-02/`:

```bash
set -euo pipefail
cd /home/vostrikov/projects/packages/controllm
php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 6 ? 0 : 1);'
composer validate --strict
composer install --no-interaction
vendor/bin/pint --test
vendor/bin/phpstan analyse --level=max
vendor/bin/pest packages/contracts/tests
bash scripts/with-postgres.sh vendor/bin/pest packages/core/tests tests/Conformance

cd /home/vostrikov/projects/edufy
EDUFY_PRIVATE_LOCAL_ROOT=/home/vostrikov/projects/packages EDUFY_PRIVATE_OFFLINE=1 php tools/bin/fetch-private --only=controllm
php tools/bin/fetch-private --check
```

Критерии выхода Фазы 2:
1. `controllm/packman.json` проходит строгую JSON Schema валидацию против `packman/packages/devtools/resources/schemas/packman.schema.json`.
2. Все тесты `packages/contracts`, `packages/core` (на реальном PostgreSQL 19 `server_version_num >= 190000`), `tests/Conformance/AgeltoParityConformanceTest` (`E2E-18`) и crash-replay drills вернули `exit 0`.
3. Репозиторий `controllm` имеет чистый коммит (и тег `v0.1.0`), `0` упоминаний `edufy` в коде пакета, и точный 40-hex SHA запинован в `edufy/architecture/manifests/private-packages.json` (ТОЛЬКО субпакеты `axiomasoft/controllm-contracts` с `consumers: ["ai", "commerce", "files"]` и `axiomasoft/controllm` с `consumers: ["ai"]`; `axiomasoft/controllm-tariffler` по пути `packages/tariffler` с `consumers: ["commerce"]` добавляется строго в `P4.6`!).

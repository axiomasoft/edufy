# Фаза 5 — Интеграция `Billium` (`standalone-billium`) в `commerce/Billing`

**Цель фазы:** подключить `axiomasoft/billium-contracts` и `axiomasoft/billium-core` (ревизия `2027-01` с upstream-поддержкой целевой PG-схемы `commerce`, параметризацией `LockSet`/`OnlineDdl`, `unit = 'credit'` и закрывающих документов из `P4.3`) в `apps/commerce`, обеспечить валидную закрытую конфигурацию `BilliumOptions` с унифицированными Laravel-подключениями `commerce` и `commerce_maintenance`, нулевое число объектов `public.billium_*`, общую декларацию ACL для `tools/bin/db` (`grantsOn()` + `matrix()`), единый предохранитель teardown для C10 `migrate:reset`, независимую финансовую сессию (`FinancialAdmissionToken`), транзакционный RLS внутри `DatabaseOperationRunner::run()` (строго при Tx0 на входе, по реальной DDL-матрице таблиц с/без `installation_ref`), два отдельных налоговых SPI-адаптера над датированной политикой РФ (НДС 22% с 2026-01-01, по-строчная `operationCategory`, `DocumentTaxArithmetic::calculate()`), детерминированный PDF-рендер Счёт/Акт/УПД с `VaulterDocumentStorage` (хранение по ст. 29 402-ФЗ: жёсткий минимум `>= 5` лет, исключающая граница `(reportingYear + minYears + 1)-01-01T00:00:00Z`), платёжные/фискальные драйверы (`YooKassa`, `BankTransfer`, `AtolFiscalDriver`) и реальную production-замену заглушек `Unavailable*` с долговечным журналом сверки.

**Опорные материалы:**
- [specs/06-billium-integration.md](../../specs/06-billium-integration.md)
- [examples/config/billium.edufy.php](../../examples/config/billium.edufy.php)
- [examples/php/billium_host_adapters.php](../../examples/php/billium_host_adapters.php)
- [examples/manifests/commerce-service.target.json](../../examples/manifests/commerce-service.target.json)
- [examples/manifests/batch-phase-05.json](../../examples/manifests/batch-phase-05.json)

---

## Состав и порядок подзадач фазы 5

> **Ограничение параллельности:** все подзадачи фазы 5 изменяют репозиторий `edufy` (`apps/commerce`, `modules/commerce/*`, `architecture/manifests/*`) и выполняются **строго последовательно (`parallel=1`)** в порядке `P5.1 → P5.2 → P5.3 → P5.4`.

| Подзадача | Файл | Репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер (`исполнитель != ревьюер`) | Зависимости |
|---|---|---|---|---|---|---|
| **P5.1** | [P5.1-billium-package-wiring-and-runtime-spis.md](P5.1-billium-package-wiring-and-runtime-spis.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P1.3`, `P4.3` |
| **P5.2** | [P5.2-billium-taxes-documents-and-vaulter-storage.md](P5.2-billium-taxes-documents-and-vaulter-storage.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P5.1`, `P3.4` |
| **P5.3** | [P5.3-billium-payment-and-fiscal-drivers.md](P5.3-billium-payment-and-fiscal-drivers.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P5.2` |
| **P5.4** | [P5.4-billium-usage-rating-and-stub-promotion.md](P5.4-billium-usage-rating-and-stub-promotion.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P5.3` |

---

## Инварианты приёмки фазы 5

1. **Закрытая конфигурация (`BilliumOptions::TOP_KEYS`) и подключения:** `apps/commerce/config/billium.php` содержит строго разрешённые ключи пакета (`modules.composition => 'standalone-billium'`, `schema => 'commerce'`, `connection => 'commerce'`, `outbox.maintenance_connection => 'commerce_maintenance'`); оба подключения зарегистрированы в `apps/commerce/config/database.php`; хост-настройки вынесены в `apps/commerce/config/edufy-billing-host.php` (`expected_spec_revision`, `financial_session_authority`, `bindings` → `Billing\Infrastructure\Billium\Runtime\*`).
2. **Чистая PG-схема `commerce`, общая декларация ACL и 51 роль:** после установки миграцией `2026_12_01_000100_install_billium_schema.php` под `commerce_migrator` в схеме `public` ровно **0** объектов `billium_*`; `tools/bin/db` использует общую декларацию ACL в `grantsOn()` и `matrix()` (включая полный revoke на `billium_feed_bootstrap_pin_auth` и колоночные права), подтверждённую после **2x** `php tools/bin/db grants commerce`; деструктивный `down()` требует одновременно **ВСЕ ЧЕТЫРЕ** run-bound предпосылки (`OwnerAdmission` + `EDUFY_DB_DISPOSABLE=1` + валидный `TEST_RUN_ID` с `current_database() === 'edufy_clean_' . $runId` + комментарий БД `shobj_description === 'edufy-test-run:' . $runId`, `Audit B5 #21`).
3. **Независимая финансовая сессия и транзакционный RLS внутри `DatabaseOperationRunner::run()`:** `FinancialAdmissionToken` валидируется по источнику, независимому от копии финансовой БД; внешний host TX вокруг `DatabaseOperationRunner::run()` **запрещён** (runner требует Tx0 и сам вызывает `RlsSessionContext::apply()` в своей транзакции); хост-политики RLS включаются строго через **`ENABLE ROW LEVEL SECURITY` БЕЗ `FORCE ROW LEVEL SECURITY`** (`enforce_for_table_owner => false` — владелец `commerce_migrator` обходит RLS, а не-владелец `commerce_runtime` строго ограничен!) по полной **8-сегментной** матрице DDL всех **152** таблиц post-`P4.3` (pre-`P4.3` baseline = `151` + `billium_document_delivery` = `152`: A=58, B=50 [baseline 49, вкл. все 11 `billium_document_*`], C=5, D1=11, D2a=3 `source_scope` [`billium_outbox_command`, `billium_feed_subscription`, `billium_feed_bootstrap_lease`], D2b=2 `routing_scope_key` [`billium_authority_route`, `billium_intent_binding`], D3=20 parent-FK вкл. `billium_outbox_command_delivery`, D4=3 pure control-plane, `Audit B4 #1; B5 #2, #3, #20`).
4. **Налоговая политика 2026+, `DocumentTaxArithmetic` и 402-ФЗ ст. 29:** `EdufyDocumentTaxSnapshotAdapter` берёт замороженный `taxPoint` (НЕ `now()`), передаёт `operationCategory` по строке и вызывает `DocumentTaxArithmetic::calculate()`; удержание первичных документов имеет неснижаемый минимум `max(5, $configuredYears)` и исключающую границу `(reportingYear + minYears + 1)-01-01T00:00:00Z`.

---

## Гейт выхода Фазы 5

```bash
set -euo pipefail
mkdir -p storage/hybrid/packs-int/P5/{db,isolation,contracts}
php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check
php tools/bin/contracts doubles --owner=commerce
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded in preflight}"
BASE_TMP="$(mktemp -d)"
trap 'rm -rf "$BASE_TMP"' EXIT
git archive "${EDUFY_BASE_SHA}" contracts | tar -x -C "$BASE_TMP"
php tools/bin/contracts compat --base-dir="$BASE_TMP/contracts" > storage/hybrid/packs-int/P5/contracts/compat.json
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' storage/hybrid/packs-int/P5/contracts/compat.json
tools/bin/suite --batch plan/packs-int/examples/manifests/batch-phase-05.json
TEST_RUN_ID=p5_billium DB_TEST_OUT=storage/hybrid/packs-int/P5/db bash tools/tests/db-clean-install.sh
cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress && cd ../..
php tools/bin/isolation commerce --out="storage/hybrid/packs-int/P5/isolation"
php tools/tests/isolation-gate.php "storage/hybrid/packs-int/P5/isolation/commerce.json"
```

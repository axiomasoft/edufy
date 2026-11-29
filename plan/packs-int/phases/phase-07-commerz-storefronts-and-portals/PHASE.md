# Фаза 7 — Интеграция `Commerz` (интернет-магазины, школьные порталы, B2B-закупки и `Marketplace`)

**Цель фазы:** подключить `axiomasoft/commerz` (10 runtime-пакетов с `brick/math ^1.0`, `cmz_cart_placements` с PG `placement_mode` FK + составными прямыми FK `(order_id, cart_id)`/`(order_group_id, cart_id)` [ORD-01] и `MultiOrderPlacementCoordinator` из `P4.4`) в `apps/commerce` (`modules/commerce/Marketplace`) в поддерживаемом режиме `StockMode::Inventory` (`'inventory'`) с `commerz-sales.php` (`multi_seller_split => true`), развернуть глобальный интернет-магазин `edufy_main`, B2B/B2G-портал `edufy_b2b` и динамические школьные порталы `school_<id>` со строгой защитой `SchoolChannelIsolationGuard`, вынести пакеты кредитов в `mkt_ai_credit_packs` (единая колонка `title`), реализовать 4 `SellableProvider` поверх Deptrac-безопасного `Marketplace\Contracts\Purchase\PurchaseAdmissionPort::admit()`, `VaulterAssetResolver` через выделенную операцию `files.commerce_assets.issue_read_grant`, `BilliumPaymentGateway` + `BilliumB2bInvoiceGateway` + B2B/renewal placement (строго через `Billing\Contracts\{CommerceFulfillmentPort,RefundAuthorizationPort,Payments\BillingPaymentPort}`), order-level `mkt_payment_group_allocations`, line-level `mkt_order_line_fulfillments` (`cmz:order:{o}:line:{l}:fulfill`, с явной веткой `PhysicalShipmentFulfillmentPort` → `'awaiting_shipment'` + непустой `shipment_dispatch_id` для физического мерча и fail-closed на неизвестный sellable, `Audit B5 #12`), `mkt_payment_refund_bindings` (с crash-safe состояниями `'frozen_pending_submit' → 'submitted' → 'settled' | 'failed_released'`, освобождением freeze при `findRefund() === null`, и по-строчным разрешением `PaymentOrderTargetResolver::resolveForRefund()` через `cmz_refunds.return_id → cmz_return_lines.order_line_id`, `Audit B5 #4, #17`), неизменяемый `paid_at` из реальной таблицы `cmz_order_events` и пред-PSP авторизацию/заморозку гранта ВНУТРИ `BilliumPaymentGateway::refund()` (с `PaymentDeclined` → `RefundStatus::Failed` при блокировке, `E2E-14`, `Audit B4 #5`).

**Опорные материалы:**
- [specs/08-commerz-storefronts-and-portals.md](../../specs/08-commerz-storefronts-and-portals.md)
- [examples/config/commerz.edufy.php](../../examples/config/commerz.edufy.php)
- [examples/php/commerz_edufy_sellables_and_gateway.php](../../examples/php/commerz_edufy_sellables_and_gateway.php)
- [examples/manifests/commerce-service.target.json](../../examples/manifests/commerce-service.target.json)
- [examples/manifests/batch-phase-07.json](../../examples/manifests/batch-phase-07.json)

---

## Состав и порядок подзадач фазы 7

> **Ограничение параллельности:** все подзадачи фазы 7 изменяют репозиторий `edufy` (`apps/commerce`, `modules/commerce/*`, `contracts/commerce/*`) и выполняются **строго последовательно (`parallel=1`)** в порядке `P7.1 → P7.2 → P7.3`.

| Подзадача | Файл | Репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер (`исполнитель != ревьюер`) | Зависимости |
|---|---|---|---|---|---|---|
| **P7.1** | [P7.1-commerz-wiring-stores-channels-and-isolation.md](P7.1-commerz-wiring-stores-channels-and-isolation.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P4.4`, `P5.4`, `P6.1` |
| **P7.2** | [P7.2-edufy-sellables-vaulter-assets-and-b2b.md](P7.2-edufy-sellables-vaulter-assets-and-b2b.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P7.1`, `P3.4`, `P6.1` |
| **P7.3** | [P7.3-billium-gateway-fulfillment-and-marketplace-split.md](P7.3-billium-gateway-fulfillment-and-marketplace-split.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P7.2`, `P6.4` |

---

## Гейт выхода Фазы 7

```bash
set -euo pipefail
mkdir -p storage/hybrid/packs-int/P7/{db,isolation,contracts-base}
php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check

# Непустая N/N-1 проверка совместимости контрактов по явному base-dir (запрет silent fallback!)
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded in preflight}"
rm -rf storage/hybrid/packs-int/P7/contracts-base && mkdir -p storage/hybrid/packs-int/P7/contracts-base
git archive "$EDUFY_BASE_SHA" contracts | tar -x --strip-components=1 -C storage/hybrid/packs-int/P7/contracts-base
test -d storage/hybrid/packs-int/P7/contracts-base/_shared
php tools/bin/contracts compat --base-dir="storage/hybrid/packs-int/P7/contracts-base" --out="storage/hybrid/packs-int/P7/contracts-compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' storage/hybrid/packs-int/P7/contracts-compat.json

php tools/bin/contracts doubles --owner=commerce
tools/bin/suite --batch plan/packs-int/examples/manifests/batch-phase-07.json
TEST_RUN_ID=p7_commerz DB_TEST_OUT=storage/hybrid/packs-int/P7/db bash tools/tests/db-clean-install.sh
cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress && cd ../..
for s in commerce files; do
  php tools/bin/isolation "$s" --out="storage/hybrid/packs-int/P7/isolation"
  php tools/tests/isolation-gate.php "storage/hybrid/packs-int/P7/isolation/$s.json"
done
```

# Фаза 6 — Интеграция `Tariffler` + `ControLLM` (многоуровневые тарифы, делегирование квот и движок ИИ-кредитов)

**Цель фазы:** подключить `Tariffler` (`core` + `sponsorship` + `quotas`) и `ControLLM` (`controllm-tariffler` в `apps/commerce`, `controllm` в `apps/ai`), проверить отключение автозагрузки миграций на реально загруженных провайдерах, запустить все 5 семейств тарифов (`b2g_ministry`, `b2b_public_school`, `b2b_private_school`, `b2c_parent`, `b2c_tutor`) включая `tutor.seconds@v1`, единый UUID `space_id`, все 4 события отзыва полномочий (включая каноническое `contingent.school_enrollment.closed` и spend-time freshness), owner-операции для BFF с унифицированной схемой балансов двух кошельков, многоуровневое делегирование (`bil_tariffler_pool_refs`, двухфазный `prepare()` [Tx0] + `executePrepared()` внутри `PostgresIdempotencyRegistry::runCommand()` с внешним retry `40P01`/`55P03` до `WireKernel` и единым порядком блокировок D6), N-1 неизменный Wire v1 + выделенные операции `reserve_v2`, `capture_v2`, `authorize_dispatch` (с проверкой `WireResult::$replayed === false` и локальным one-shot CAS в `AiCore` до egress!) и `budget_preview`, единую таблицу `bil_reservation_routing` (`financial_owner`) с N-1 backfill, реальные LLM/Loqum драйверы и `ai.controllm.rate_cards.{list,upsert}` / `ai.runs.events.read` в `AiCore`, унифицированный протокол полноты окна `ai.usage.window_closed` и обратимый cutover с `bil_credit_accounts` (дефолт режима `legacy`, полный ledger-баланс и атомарная заморозка грантов при откате).

**Опорные материалы:**
- [specs/07-tariffler-and-ai-credits-integration.md](../../specs/07-tariffler-and-ai-credits-integration.md)
- [examples/config/tariffler.edufy.php](../../examples/config/tariffler.edufy.php)
- [examples/config/controllm.edufy.php](../../examples/config/controllm.edufy.php)
- [examples/php/tariffler_edufy_authority_and_spillover.php](../../examples/php/tariffler_edufy_authority_and_spillover.php)
- [examples/contracts/commerce_reservations_v2.json](../../examples/contracts/commerce_reservations_v2.json)
- [examples/manifests/ai-service.target.json](../../examples/manifests/ai-service.target.json)
- [examples/manifests/batch-phase-06.json](../../examples/manifests/batch-phase-06.json)

---

## Состав и порядок подзадач фазы 6

> **Ограничение параллельности:** все подзадачи фазы 6 изменяют репозиторий `edufy` (`apps/commerce`, `apps/ai`, `contracts/*`, `architecture/manifests/*`) и выполняются **строго последовательно (`parallel=1`)** в порядке `P6.1 → P6.2 → P6.3 → P6.4`.

| Подзадача | Файл | Репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер (`исполнитель != ревьюер`) | Зависимости |
|---|---|---|---|---|---|---|
| **P6.1** | [P6.1-tariffler-wiring-authority-and-catalog-seeds.md](P6.1-tariffler-wiring-authority-and-catalog-seeds.md) | `edufy` | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(эскалация → `Gemini 4 Neon`)* | `P1.4`, `P4.6`, `P5.4` |
| **P6.2** | [P6.2-hierarchy-delegation-spillover-and-sublimits.md](P6.2-hierarchy-delegation-spillover-and-sublimits.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P6.1` |
| **P6.3** | [P6.3-controllm-in-aicore-and-wire-v2-reservations.md](P6.3-controllm-in-aicore-and-wire-v2-reservations.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P6.2` |
| **P6.4** | [P6.4-billable-overage-relay-and-legacy-cutover.md](P6.4-billable-overage-relay-and-legacy-cutover.md) | `edufy` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P6.3`, `P5.4` |

---

## Гейт выхода Фазы 6

```bash
set -euo pipefail
mkdir -p storage/hybrid/packs-int/P6/{db,isolation,contracts-base}
php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check

# Непустая N/N-1 проверка совместимости контрактов по явному base-dir (запрет ложного PASS!)
BASE_SHA="${EDUFY_BASE_SHA:-6503d7ba675645364dd5475f927e4c42a0a94125}"
rm -rf storage/hybrid/packs-int/P6/contracts-base && mkdir -p storage/hybrid/packs-int/P6/contracts-base
git archive "$BASE_SHA" contracts | tar -x --strip-components=1 -C storage/hybrid/packs-int/P6/contracts-base
test -d storage/hybrid/packs-int/P6/contracts-base/_shared
php tools/bin/contracts compat --base-dir="storage/hybrid/packs-int/P6/contracts-base" --out="storage/hybrid/packs-int/P6/contracts-compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' storage/hybrid/packs-int/P6/contracts-compat.json

php tools/bin/contracts doubles
tools/bin/suite --batch plan/packs-int/examples/manifests/batch-phase-06.json
TEST_RUN_ID=p6_tariffler DB_TEST_OUT=storage/hybrid/packs-int/P6/db bash tools/tests/db-clean-install.sh
for s in commerce ai; do
  php tools/bin/isolation "$s" --out="storage/hybrid/packs-int/P6/isolation"
  php tools/tests/isolation-gate.php "storage/hybrid/packs-int/P6/isolation/$s.json"
done
```

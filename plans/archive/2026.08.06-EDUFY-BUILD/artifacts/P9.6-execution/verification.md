# P9.6 execution verification

**Item:** P9.6 — реконсиляция по хвосту (A/B), отчёт расхода, bill-shock guardrails
**Date:** 2026-09-22
**Executor:** grok-4.7 / frontier/high. Требуемый маршрут implementation/high; фактический frontier/high — overshoot. Аргументы процесса `cursor-agent` не содержат `--model`/`--workspace`/`task:` (`ROUTE_LAUNCH_UNAVAILABLE`). Живая сессия — grok-4.7, thread `71e0c83c-a5db-44aa-b543-556819e01533`.
**DB:** `edufy_test`
**P16.7:** GREEN. Уравнение C не реализуется: третьего учёта `feature_usages` нет (D109/H-2). Расхождение с DP-07 §2.5 и тестом T-5 записано здесь и в Completion Notes. `EquationCWaiverDetector` возвращает `H-2:equation_c_waived`.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `make test ARGS="--testsuite=Feature --filter=BillingReconciliation"` | **10 passed** (39 assertions), seed `1790088965`, exit 0 |
| `make test ARGS="--testsuite=Feature --filter=AiCoreReconciliation"` | **4 passed** (14 assertions), seed `1790088826`, exit 0 |
| `make test ARGS="--testsuite=Arch"` | **74 passed** (1326 assertions), seed `1790088836`, exit 0; `BillingAiCoreBoundaryTest` зелёный |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |

## Acceptance

1. Искусственный разрыв цепочки найден, инцидент `billing.chain.break` и audit `billing.reconcile.chain_break` созданы, число строк ledger не изменилось.
2. `completed`-прогон без `credit_entry_id` досписан один раз; повтор `ai:reconcile:credits` не создаёт вторую проводку.
3. `consume`-сирота даёт `adjustment` с непустым `comment`.
4. На счёте с 100000 проводок и свежим чекпоинтом сверка читает и публикует 2 строки хвоста (`dailyTailRowsRead=2`), это меньше порога 1000.
5. Burn-алерты 75/90/100 уходят по одному разу; повторный consume не дублирует. Low-balance — один раз до восстановления.
6. `Modules/Billing` не импортирует модели `AiCore`.
7. Отчёт «куда ушли кредиты» за период сходится с Σ|consume| (`5.0000`).
8. Полный реплей только с флагом; `replay_cost_rows` называет число прочитанных строк. Счёт без чекпоинта назван в отчёте и не реплеится молча.
9. Наследные guardrails на месте: `billing.overdraft_buffer_credits=0` и `ReserveCredits`, структурный анти-overage (`unit_price` отсутствует в Billing), `AutoTopupGuard`, отчёт расхода в AiCore.

Алерты идут событиями реестра P5.3, категория `billing`: `billing.chain.break`, `billing.burn.threshold`, `billing.balance.low`, `aicore.credit.bijection_repair`. Повтор джоба не шлёт второй инцидент.

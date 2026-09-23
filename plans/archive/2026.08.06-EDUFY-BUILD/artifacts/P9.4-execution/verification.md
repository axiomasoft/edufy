# P9.4 execution verification

**Item:** P9.4 — гранты и entitlement: reset/rollover/expiry, plan-change, `EntitlementPort`
**Date:** 2026-09-22
**Executor:** grok-4.7 / frontier/high. Требуемый маршрут implementation/high; фактический frontier/high — overshoot. Аргументы процесса `cursor-agent` не содержат `--model`/`--workspace`/`task:` (`ROUTE_LAUNCH_UNAVAILABLE`). Живая сессия — grok-4.7, thread `483885eb-b5e0-45be-858c-702b705c0d90`.
**DB:** `edufy_test`

## Escalation gates

P0.2 закрыт как greenfield-снос as-is-слоя, носитель гранта — `bil_entitlements` (D109). P0.11 назвал механизмы инв. 47 (сервис + инвариант-тест) и 49 (partial unique). Эскалации нет. `feature_usages` не создаётся (уравнение C снято). `billing.purchased_expiry_months > 0` останавливает джоб, FIFO не реализуется.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `make test ARGS="--testsuite=Feature --filter=BillingGrants"` | **9 passed** (23 assertions), seed `1790085774`, exit 0 |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |

## Acceptance

1. Вариант Б: грант 1000, consume 700, purchase 40, balance 340 → `expiry` ровно `-300.0000`, затем один `plan_grant` на `2026-09`.
2. Повторный `ResetGrants` падает на partial unique `plan_grant` и оставляет одну строку периода.
3. `billing.grant_rollover=full` — `expiry` нет.
4. Plan-change пишет `period_key=2026-09:plan-change:premium` и не конфликтует с месячным `2026-09`. Отрицательная дельта отклоняется до записи (клоубэка нет).
5. `EntitlementPort`: строка `enabled=true`/`false`, отсутствие строки + `default_enabled && is_active`.
6. Детектор возвращает счета без строки `ai_credits`.
7. `purchased_expiry_months=1` → `GrantsEscalationException` `billing.purchased_expiry_months_unsupported`, команда `billing:grants:reset` завершается с кодом 1.

Порядок транзакции: блокировка счёта, `expiry` закрываемого периода, затем `plan_grant` нового. События `billing.grant.expired` и `billing.grant.applied` попадают в outbox. Назначение entitlement пишет `billing.entitlement.assigned`.

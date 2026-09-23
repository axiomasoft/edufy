# P9.7 execution verification

**Item:** P9.7 — инвариантный слой денег и retention/erasure контура `bil_`
**Date:** 2026-09-22
**Executor:** grok-4.7 / frontier/high. Требуемый маршрут implementation/high; фактический frontier/high — overshoot. Аргументы процесса `cursor-agent` не содержат `--model`/`--workspace`/`task:` (`ROUTE_LAUNCH_UNAVAILABLE`). Живая сессия — grok-4.7, thread `01791ae3-f630-47ff-8e59-0ad9a7f4d17c`.
**DB:** `edufy_test`
**Count:** 15 правил: 15 с механизмом реестра P0.11 или принятым решением фазы, 0 эскалировано по молчанию реестра. Уравнение C снято (H-2). P0.13 не назвал норму и срок хранения платёжных документов (OQ-22): retain инвойсов, платежей и счетов структурный, не ссылка на 402-ФЗ.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, контейнер `edufy_pgsql` healthy |
| `make test ARGS="--testsuite=Feature --filter=BillingInvariants"` | **48 passed** (98 assertions), seed `1790089952`, exit 0 |
| `make test ARGS="--testsuite=Arch --filter=BillingPerimeter"` | **3 passed** (6 assertions), seed `1790089983`, exit 0 |
| `make test ARGS="--testsuite=Arch --filter=DataLifecycleCoverage"` | **6 passed** (164 assertions), seed `1790089984`, exit 0; негатив снятого обработчика красный |
| `bash scripts/check-carry-forward.sh` | **GREEN**, MISSING 0 |

## Coverage

| Rule | Mechanism | Detector | Negative |
|:--|:--|:--|:--|
| 2 | `UNIQUE NULLS NOT DISTINCT (account_id, prev_entry_id)` + триггер append-only | `AccountBalanceMismatchDetector` | UPDATE `bil_credit_entries` падает на БД |
| 6 | partial unique `consume(reference)` + сервис списания | `UnconsumedCompletedTaskDetector` | второй consume на тот же reference отвергается индексом |
| 41 | одна транзакция перехода и consume; связь через `reference` | `OrphanConsumeEntryDetector` | откат после INSERT проводки откатывает списание |
| 45 | `EntitlementPort` в момент публикации; путь публикации — P10/P12 | контракт порта | `enabled=false` отвергается до публикации |
| 46 | тот же partial unique; `reference` обязателен | `ConsumeWithoutReferenceDetector` | consume без reference отвергается |
| 47 | reset-job: сгорает `min(остаток гранта, balance)` | `GrantExpiryOverburnDetector` | купленные кредиты при `rollover=none` не сгорают |
| 48 | гейт при создании по агрегату слотов, не по `ai_tasks` | план запроса гейта | balance 10 и estimate 8 пропускают один слот |
| 49 | partial unique `plan_grant(account, period_key)` | `DuplicatePlanGrantDetector` | повторный reset отвергается индексом |
| 50 | `unit_price=0` и единственный путь пополнения `purchase` | скан исходников Billing | пути auto-overage нет |
| 51 | `purchase` на `issued` только при `postpaid_invoicing=on` | `IssuedPurchaseWhenPrepaidDetector` | отрицательной корректировки долга нет |
| 52 | платформенная роль, `comment` и `audit_log` | `ManualEntryViolationDetector` | школьная роль получает отказ и audit |
| 53 | починка A только инцидентом; UPDATE/DELETE недоступны | `ChainBreakDetector` | UPDATE цепочки падает на триггере |
| 78 | `CHECK (credits_cost = 0 OR credit_account_id IS NOT NULL)` | строки XOR | INSERT с ценой без счёта отвергается |
| 80 | линтер периметра по списку моделей, включая B2C `bil_` | `BillingPerimeterModelList` | подложенное чтение `CreditAccount` красное |
| D111 | `refunded` и `refund`-проводка в одной транзакции | `RefundedPaymentWithoutLedgerDetector` | откат проводки откатывает переход платежа |
| D110 | `unique(provider, external_event_id)` + inbox | `DuplicateWebhookInboxDetector` | повтор события даёт одну покупку |

## Retention

`#[PersonalData]` стоит на `CreditAccount`, `Invoice`, `Payment`. Обработчики зарегистрированы. Основание `bil_credit_entries` — DP-08 §2.3 (append-only, инв. 2/53). Для инвойсов, платежей и счетов вердикт P0.13 норму и срок не дал: в basis записан пробел OQ-22 и структурный запрет удаления (schema §0, tombstone). Ссылка на ст. 29 402-ФЗ снята.

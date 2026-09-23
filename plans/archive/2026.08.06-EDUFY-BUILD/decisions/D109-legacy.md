---
id: D109
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Носитель гранта и entitlement — собственная таблица `bil_entitlements`; третий учёт НЕ воссоздаётся.** Форма — per-holder override (единственная, что переживает отсутствие тарифного слоя): `account_id`, `feature_code str(40)`, `enabled`, `value decimal(14,4)?` (для `ai_credits` — грант периода), `reset_interval str(10)?`, `unique(account_id, feature_code)`. Одна таблица закрывает грант и включение агента (`feature_code = 'agent:<code>'`), давая реализацию порту `EntitlementPort`, объявленному деградацией в D97. Счётчик периода производен от ledger (`Σ

## Почему

consume

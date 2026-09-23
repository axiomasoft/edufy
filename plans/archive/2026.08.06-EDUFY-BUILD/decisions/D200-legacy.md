---
id: D200
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**`period_key` СОХРАНЁН рядом с новым FK `bil_credit_entries.subscription_id`: идемпотентность и ссылочная целостность — разные оси.** Scope Included `P0.3` п. 4 несёт скобку «текстовый `period_key` без ссылочной целостности снимается»; исполнена как снятие РОЛИ (быть единственным следом происхождения гранта), не колонки. Основание: циклы независимы — период гранта `feature_plan.reset_interval` (месяц) против периода подписки `plans.billing_period` (может быть год), DP-07 §0 п. 3, — поэтому `period_key` из `subscription_id` не выводится; удаление колонки снесло бы партиальный `unique(account_id, entry_type, period_key) WHERE entry_type='plan_grant'`, единственный гарант идемпотентности reset-job'а (DP-07 D-2), то есть сломало бы механизм ВНЕ Scope item'а (финансовая механика — `P0.5`). Форма FK: отдельная колонка `unsignedBigInteger` ВНЕ `uuidMorphs(reference)` — исключение `subscriptions` из морфа остаётся в силе (bigint в uuid-морф не помещается), имя таблицы-цели резолвится `config('subscriptionify.tables.subscriptions')`. Решающий довод — сам ТЗ `P0.3`: его **Implementation Rules** ограничивают правки DP-07 «снятием ложного основания D-3» и запрещают трогать финансовую механику (адресат `P0.5`), а `period_key` есть D-2 — ровно та механика; скобка Scope Included не может отменять явное правило того же item'а. **Consequences:** существо F-3 («восстановить нормальный FK») выполнено; буквальное прочтение скобки как «удалить колонку» отклонено с основанием, а не молча — расхождение зафиксировано в Known Deviations `P0.3` и здесь. `ON DELETE` нового FK не назначен — вердикт `P0.6` (реестр ON DELETE).

## Почему

Находка **F-3**; DP-07 §0 п. 3 (независимость циклов) + D-2 (идемпотентность reset-job'а). RAG:— (repo-grounded: `DP-07_billing-credits.md` §0 п. 2–3, §3 D-2/D-3′)

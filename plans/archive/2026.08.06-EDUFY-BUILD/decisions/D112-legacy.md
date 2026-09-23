---
id: D112
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Реконсиляция раскладывается по владению, а не по названию: уравнение A (цепочка) — в `Modules/Billing`, уравнение B (биекция `consume` ↔ прогоны) и отчёт «куда ушли кредиты» — в `Modules/AiCore`, читая ledger через объявляемый read-контракт `Billing\Contracts\CreditLedgerQuery`.** Ни один запрос `Modules/Billing` не обращается к `ai_tasks` (arch-тест). **Consequences:** сверочный контур физически разнесён по двум модулям — платим тем, что отчёт о сходимости собирается из двух источников и требует общей формы инцидент-записи; альтернатива (читать `ai_tasks` из `Billing`) создаёт ребро вправо и ломает заявленную ацикличность карты модулей

## Почему

H-12 `[Major]`: `19_MODULE_MAP` объявляет `Billing` зависящим только от `Platform`/`Identity` и утверждает «ни одно ребро не указывает вправо — циклов нет ✅», тогда как DP-07 §2.5 (уравнение B), §1 С-11 (отчёт) и §2.1 (`UPDATE ai_tasks SET credit_entry_id`) направляют чтение `Billing → AiCore`, а `AiCore` уже зависит от `Billing` (гейт кредитов). Прецедент решения — D98 (инверсия записи владельцем домена) и D74 («координатор процесса ≠ носитель факта»). RAG:— (repo-grounded: `findings/P9-canon-w8-billing-recon.md` §G, §J H-12; `research/12-p9-billing-credits.md` §4.8)

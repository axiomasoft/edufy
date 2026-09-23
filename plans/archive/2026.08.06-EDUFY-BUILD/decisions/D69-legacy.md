---
id: D69
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Единственность открытого эпизода отпуска держится partial-unique-индексом `idt_enrollment_leaves(enrollment_id) WHERE ended_at IS NULL`**, а не только Guard'ом; `EXCLUDE USING gist(enrollment_id WITH =, daterange(starts_at, COALESCE(ended_at,'infinity')) WITH &&)` ставится по форме P0.6/F-23, если `btree_gist` внедрён. **Consequences:** платим одним индексом и обязанностью превращать отказ БД в понятную ошибку сервиса; альтернатива (только Guard) не выдерживает гонку двух параллельных `leave.grant` — ровно та причина, по которой D28 предпочёл индекс сервису для членств

## Почему

Guard `leave.grant` («НЕТ уже открытого эпизода») не имеет ни одного DB-стража: у таблицы единственный `index(enrollment_id)` (F-23 `CONFIRMED` дословно). Критерий D12 сработал: «повторные строки допустимы, активная — одна» → partial unique. RAG:— (repo-grounded: `findings/P6-canon-w5-transitions-recon.md` §B.5/§D.1/§G.8/§J-10; `findings/canon-revision-audit.md` F-23)

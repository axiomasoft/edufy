---
id: D106
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Механизм сериализации проводок — ОДИН, по вердикту P0.5; advisory-lock без БД-ограничения принимается фазой как ЭСКАЛАЦИЯ.** Дефолт фазы при молчании вердикта — `SELECT … FOR UPDATE` строки счёта (DP-07 §2.1 дословно): блокировка берётся до расчёта, `balance_after` и кэш `balance` пишутся одной транзакцией. Цена решения («все списания счёта сериализуются на одной строке») называется числом замера в Completion Notes, а не умалчивается. **Consequences:** платим пропускной способностью на горячем счёте — это свойство решения, зафиксированное явно (требование Implementation Rules P0.5); при конфликте с целевой нагрузкой конфликт фиксируется замером и эскалируется, а инвариант не «смягчается»

## Почему

Канон несёт ТРИ несогласованных источника механизма (H-5): DP-07 §2.1 (`FOR UPDATE`, только в диаграмме), директива F-6 (`FOR UPDATE` ЛИБО `unique(account_id, prev_entry_id)`), вердикт P0.5 в редакции D94 (advisory-lock). Внешняя практика прямо называет advisory lock вторичным механизмом: «not automatically enforced by Postgres; if some code path forgets to lock, you lose safety» — гарантия на дисциплине кода есть класс «вакуумно-зелёного гейта» (FlexCRM §7 п. 6, пре-мортем P1/D22). RAG:✅ 2026-08-07, perplexity «PostgreSQL append-only ledger insert serialization: advisory lock vs SERIALIZABLE vs SELECT FOR UPDATE» (stackoverflow 16957638 · sectorlabs.ro/blog/2024/10/11 · dev.to/aws-heroes) — выжимка `findings/P9-canon-w8-billing-recon.md` §K.2

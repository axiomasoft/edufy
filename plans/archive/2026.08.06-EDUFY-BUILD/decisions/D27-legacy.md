---
id: D27
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Границы FSM-01 в фазе P2:** реализуется ТОЛЬКО ребро `enrollment.activate` (единственное, порождающее членство) как публичный вход `Contingent\Contracts`; фазы заявки (`request`/`register`/`take_in_review`/`approve`/`reject`/`cancel`) и их носитель `pub_enrollment_requests` — фаза P10 (домен `pub_`, владелец `Showcase`). Коллизия «процесс в `Contingent`, таблица в `Showcase`» решается write-фасадом `Showcase\Contracts` (P10), а не прямой записью в чужую таблицу. **Consequences:** до P10 активация инициируется административным входом без лид-трассы, `entry_order_ref` приходит payload'ом, AC-2/AC-4 спеки FSM-01 проверяемы лишь частично — фаза не выдаёт себя за полную реализацию FSM-01, граница записана в Phase Context и в Scope Excluded P2.5

## Почему

Разведка вскрыла, что три из шести состояний FSM-01 и Guard (а) не имеют носителя без delta-candidates на `pub_enrollment_requests`, а правило карты модулей запрещает запись в чужую таблицу. Создавать `pub_`-таблицу в W1 значило бы тащить домен витрины в фазу identity. RAG:— (repo-grounded: `findings/P2-canon-w1-identity-recon.md` §A.1/§A.6/§I п.3–4; `docs/03_Dev/design/19_MODULE_MAP.md` §1/§3.1)

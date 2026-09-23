---
id: D71
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**FSM-20 объявляет порты `Contingent\Contracts\SanctionGate` и `PrescreenPort`; реализация — фаза P10, до неё действуют безопасные дефолты:** fast-track **deny-by-default** (без возможности проверить санкцию не выдаётся — заявитель идёт полным циклом), пре-скрин **fail-closed** («не сконфигурирован» → `in_review` с флагом «пре-скрин не завершён», НИКОГДА не `approved`). **Consequences:** до фазы P10 учитель, уже верифицированный в школе A, проходит в школе B полный цикл — осознанная потеря удобства ради того, что непроверенный взрослый не получает доступ к детям; полное доказательство ветки fast-track — обязательство P10, названное в `handoff.Remaining`

## Почему

Guard fast-track читает `mod_sanctions`, четыре ребра вызывают ModKit — обе зависимости в фазе P10, стоящей ПРАВЕЕ `Contingent` в DAG (прямой вызов запрещён), а FK на таблицу будущей фазы физически невозможен. Форма fail-closed не изобретена: канон задаёт её для таймаута hold дословно. RAG:— (repo-grounded: `findings/P6-canon-w5-transitions-recon.md` §B.8/§E/§J-7/§J-17)

---
id: D29
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Класс-членство живёт по единственному паттерну close+open**; reuse-UPDATE-паттерн DP-01 §2.1 (`Left → Active` на той же строке) не реализуется — его снимает P0.6/F-33 вместе с заменой `unique(student_id, class_id)` на partial `WHERE is_active = true`. **Consequences:** если исполнение P0.6 не снимет reuse-паттерн из DP-01 §2.1, item P2.2 обязан ЭСКАЛИРОВАТЬ, а не выбирать сторону: два паттерна на одной таблице дают либо падение на unique при возврате из отпуска, либо тихую потерю истории

## Почему

Прямой конфликт канона, найденный разведкой: FSM-08 `leave.return` и DP-12 TR-3 требуют НОВУЮ класс-строку, DP-01 §2.1 для того же класса того же года требует reuse строки. Ветвление в каноне не задано. RAG:— (repo-grounded: `findings/P2-canon-w1-identity-recon.md` §D.1/§B/§I п.2; `phases/P0.md` item P0.6, F-33)

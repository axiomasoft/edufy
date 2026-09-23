---
id: D67
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Три PHP-enum'а координаторов (`ExpulsionStatus`, `ClassTransferStatus`, `StaffVerificationStatus`) + CHECK-домены из ЕДИНОГО источника; терминал FSM-05 — `reassigned`, а не `completed`.** Внесение enum'ов в каталог §4 канона — долг P0.15. **Consequences:** значение `completed` из §3.17 в коде не появляется, то есть код расходится с буквой БД-спеки до её правки P0.15 — расхождение фиксируется в Completion Notes P6.1; альтернатива (принять `completed`) разошлась бы с именем ребра `execute` и AC-1 спеки, то есть сломала бы источник, а не транскрипцию

## Почему

Каталог §4 не содержит статусов трёх координаторов вовсе (греп 0), при этом partial-unique верификации построен на строковых литералах: значение вне списка молча выпадает из индекса (F-21/F-27). Имена и значения §3.17 «присвоены при транскрипции P6.2, не заданы явно в источнике» — источником остаётся FSM-спека. RAG:— (repo-grounded: `findings/P6-canon-w5-transitions-recon.md` §D.2/§D.3/§J-12/§J-13; `findings/canon-revision-audit.md` F-21/F-27)

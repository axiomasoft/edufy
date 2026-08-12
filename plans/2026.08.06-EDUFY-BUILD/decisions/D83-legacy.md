---
id: D83
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Допуск внешнего руководителя — СОБСТВЕННЫЙ носитель `org_club_staff_verifications` в `Modules/Clubs` + собственная машина `club_vetting`, тиражирующая топологию FSM-20.** Абстракция «одна машина допуска на двух потребителей» НЕ вводится (Rule of Three, прямая директива P6.6), кандидат на вынос адресуется P0.9. Порты `SanctionGate`/`PrescreenPort` ПЕРЕИСПОЛЬЗУЮТСЯ из `Contingent\Contracts` (ребро `Clubs → Contingent` в карте есть) с безопасными дефолтами D71; карта в редакции P0.9 назначила портам иного владельца → исполняется карта

## Почему

`idt_staff_verifications` привязана строго к `idt_school_staff` — для внешнего руководителя контура не существует (F-86). Расширение чужой таблицы морфом означало бы реопен фазы P6 и запись чужого домена в чужую таблицу — цена выше выигрыша. RAG:— (repo-grounded: `findings/P7-canon-wd2-clubs-recon.md` §G.3; `phases/P6.md` item P6.6)

---
id: D125
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Витрина: `pub_enrollment_requests.status` расширяется до шести значений (`new/contacted/approved/enrolled/rejected/cancelled`) — носители Delta-candidate №1/№2 спеки FSM-01; заявка ведётся ТОЛЬКО через write-фасад `Showcase\Contracts`, активация — вызовом `Contingent\Contracts\EnrollmentService` фазы P2.5, прямая запись членства из `Showcase` запрещена и ловится arch-тестом.** Дедупликация лидов не строится

## Почему

Долг D27: фаза P2 реализовала только ребро `activate`, фазы заявки адресованы сюда; состояние `approved` обязательно СТРУКТУРНО — решение о приёме принимается весной, членство активируется 1 сентября, и активная строка с будущим `enrolled_at` подделала бы контингент гос-витрин (FSM-01 §5 п.7). Отсутствие дедупликации объявлено каноном осознанным свойством лидгена (§5 п.6), от двойной активации страхует инв. 92. Приём «координатор процесса ≠ носитель факта» — D74. RAG:— (repo-grounded: `plans/EDUFY-2/root/10_design/processes/FSM-01_student-enrollment.md` §3/§4/§5; `plan.md` §5 D27)

---
id: D54
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Носитель заявки `erasure_requests` создаётся этой фазой**, владелец — `Modules/Platform` (бездоменный механизм рядом с `audit_logs` и реестром D53): `subject_user_id`, `requested_by`, `requested_at`, `sla_due_at`, `status`, `completed_at?`, `rejection_reason?`, `school_id?`. **Гейт:** карта модулей в редакции P0.9 назвала иного владельца → исполняется карта. **Consequences:** SLA 30 дней становится измеримым и детектируемым; платим тем, что presentation-слой заявки (endpoint + step-up 2FA) приходит позже волной витрин P10 — до неё заявка заводится административным входом, ограничение названо в `handoff.Remaining`

## Почему

`Legal_Compliance.md` объявляет endpoint `POST /students/{id}/erasure-requests` и SLA 30 дней, а таблицы заявки в схеме нет нигде (грепом 0 совпадений): SLA нечем измерить, потому что нет строки с датой подачи. RAG:— (repo-grounded: `findings/P5-canon-w4-files-notifications-recon.md` §F.5/§G.3/§J-15; `docs/03_Dev/Legal_Compliance.md`:119/:131)

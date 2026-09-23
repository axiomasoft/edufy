---
id: D30
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Merge-структуры дублей аккаунтов (DP-01 D-C: `users.merged_into_id`/`merged_at`, инв. 12) и person-level AI-носители (`idt_student_profiles`, `idt_knowledge_map`) в фазу P2 не входят** — ни колонками, ни сервисом: первые не принадлежат ни W1, ни WD-1 по составу волн, вторые требуют доменов `edu_`/`ai_`. Адресата merge-контура назначает **P0.15** (пересборка roadmap); AI-носители — фаза P8. **Consequences:** до назначения адресата read-time redirect эффективного `user_id` не существует, то есть слияние дублей аккаунтов физически недоступно — ограничение названо явно и попадает во вход P0.15, а не растворяется в Pending Work закрытого item'а

## Почему

Тихо добавить колонки «раз уж таблица создаётся» значит завести мёртвую структуру без резолвера (инв. 12 требует, чтобы доменный код резолвил эффективный id при чтении) — это ровно класс дефекта «носитель есть, enforcement'а нет». RAG:— (repo-grounded: `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` §W1/WD-1; `findings/P2-canon-w1-identity-recon.md` §D.1; `docs/03_Dev/Database_Schema (Edufy).md` §5 инв. 12)

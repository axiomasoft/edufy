---
id: D26
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Восстановитель служебных таблиц фреймворка назначен.** `P1.1` сносит `create_users_table` (`users` + `password_reset_tokens` + `sessions`), `create_cache_table`, `create_jobs_table` и восстановителя не называет. Восстанавливает фаза P2 (item P2.2): `users` — модуль `Identity` (владелец по карте), служебные — корневая `database/migrations/` стоковыми миграциями Laravel 13. **Consequences:** между закрытием P1 и P2.2 живое окружение не поднимается (тестовый лейн не ломается: `phpunit.xml` держит `array`/`sync`-драйверы) — это осознанный интервал, а не дефект; он назван в `handoff.Open risks`

## Почему

Разрыв периметра сноса D19: буквальное «снести 57 миграций» уносит и служебные таблицы. Молчаливое решение исполнителя на этом месте = дефект. RAG:— (repo-grounded: `research/04-p1-greenfield-and-skeleton.md` §1.1; `database/migrations/0001_01_01_*` и `phpunit.xml` на дереве 2026-08-06)

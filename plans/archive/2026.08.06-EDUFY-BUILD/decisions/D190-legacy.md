---
id: D190
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**PostgreSQL 16 запинена в `## 0. Meta` как минимальная И целевая версия.** Основание — факт репозитория `docker/postgres/Dockerfile`:6 (`postgres:16-alpine`). План опирается на декларативное партиционирование (P0.4), `EXCLUDE USING gist` и темпоральные ключи (P0.6), `UNIQUE NULLS NOT DISTINCT` (**доступен с PG 15**, P0.6/F-27), advisory-локи (P3.3), `SERIALIZABLE` (P0.5/P9.2). Прод или стенд ниже 16 — стоп-фактор миграций, а не вопрос конфигурации

## Почему

Находка **F10 (Minor, confidence low)** аудита дизайна 2026-08-07: Meta пинила `Laravel 13 / PHP 8.3` (сверено с `composer.json` — совпадает) и молчала о СУБД, при том что нормативные вердикты фазы P0 замораживают формы ключей, доступные не во всех версиях. Дефект сегодня латентный (репо на 16), цена проявления — отвергнутая миграция волны при уже замороженном основании выбора формы. RAG:— (repo-grounded: `docker/postgres/Dockerfile`:6; `composer.json` `php ^8.3`, `laravel/framework ^13.8`)

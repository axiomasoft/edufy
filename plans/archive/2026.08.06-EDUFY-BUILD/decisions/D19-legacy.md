---
id: D19
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Периметр greenfield-сноса зафиксирован пофайлово** — `research/04-p1-greenfield-and-skeleton.md` §1: сносится `app/**` кроме `AppServiceProvider`, 57 миграций, 43 фабрики, 20 тестов, тела `routes/*`, доменные рендеры `bootstrap/app.php`, `config/{edufy,subscriptionify}.php`, зависимость `revoltify/subscriptionify`, `scripts/check-additive-migrations.sh` + его CI-шаг; остаются инфраструктура (docker/compose/Makefile/.env/CI-каркас, PG-лейн), `axioma-studio/azguard-core` и `config/az-guard.php` (нейтрализуется тремя правками, RBAC восстанавливает фаза P2). **Consequences:** снятие `revoltify/subscriptionify` означает, что подписочный контур строится в P9 на `bil_*` + Tariffler с нуля; вернуть пакет можно, но его таблицы (`plans`/`subscriptions`/`features`) в целевой схеме не значатся

## Почему

D1 требует снести legacy, но границы пофайлово не называет, а буквальное «снести `app/**`» роняет приложение: `bootstrap/app.php` импортирует `App\Exceptions\*` и `App\Support\Authorization\ApiError`, `config/az-guard.php` — `App\Guards\AppPanelProvider`. Молчаливое решение исполнителя на этом месте = дефект. RAG:— (repo-grounded: fs-скан 2026-08-06; `bootstrap/app.php`:1–13; `config/az-guard.php`:5)

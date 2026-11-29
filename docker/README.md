# Docker — edufy

Локальная инфраструктура по тому же принципу, что в sova: один app-образ
(`serversideup/php`, FPM+Nginx, **PHP 8.5**) обслуживает `app` / `queue` / `scheduler`,
рядом `pgsql` (PostgreSQL 16 **+ pgvector**), `redis` и dev-сервер `vite`.

## Состав

| Сервис | Образ / сборка | Назначение |
|---|---|---|
| `app` | `docker/php/Dockerfile` | Laravel (Nginx :8080 → host `APP_PORT`) |
| `vite` | тот же образ | dev-сервер фронта (`npm run dev`) |
| `queue` | тот же образ | `php artisan queue:work` |
| `scheduler` | тот же образ | `php artisan schedule:work` |
| `pgsql` | `docker/postgres/Dockerfile` | PostgreSQL 16 + pgvector |
| `redis` | `redis:7-alpine` | кеш / очереди / сессии |
| `reverb` *(stub)* | — | раскомментировать после `composer require laravel/reverb` |
| `docs` *(stub)* | — | раскомментировать после настройки VitePress |

Порты задаются в `.env.docker` (по умолчанию: app `8087`, vite `5177`, pgsql `5440`,
redis `6385`). `5440` совпадает с `phpunit.xml`, поэтому тесты с хоста бьют в ту же БД.
`PUID`/`PGID` в `.env.docker` = `id -u`/`id -g` хоста (обычно 1000) — иначе vite упрётся
в EACCES на node_modules.

## Быстрый старт

```bash
cp .env.docker.example .env.docker     # порты/uid-gid (по желанию подправить)
make build                              # собрать образы и поднять стек
make db-migrate                         # применить миграции
make artisan ARGS="key:generate"        # если APP_KEY ещё нет
# приложение: http://localhost:8087 , vite: http://localhost:5177
```

Все цели — `make help` (делегирует в `docker/Makefile`).

## pgvector

Таблица `lib_embeddings` использует колонку `vector` (pgvector). Образ `pgsql` собирается из
`docker/postgres/Dockerfile` — это `postgres:16-alpine` (как в sova) + собранный из исходников
pgvector. Расширение включается автоматически:
- init-скриптом `docker/postgres/init/01-test-db.sh` (при первом создании тома) — в `edufy` и `edufy_test`;
- миграцией `2026_06_17_000230_enable_pgvector_extension` (`CREATE EXTENSION IF NOT EXISTS vector`).

Для уже существующего тома: `make db-create-test` (создаёт `edufy_test` и включает pgvector в обеих БД).

### Если сборка pgvector падает на clang/llvm
Версия `clang19/llvm19-dev` в `docker/postgres/Dockerfile` привязана к alpine базового
`postgres:16-alpine`. Если база обновилась — поправить версию под текущий alpine. Быстрая
альтернатива без сборки: заменить в `compose.yaml` секцию `build:` сервиса `pgsql` на
`image: pgvector/pgvector:pg16`.

## PHP 8.5

База — `serversideup/php:8.5-fpm-nginx`. Если тег 8.5 ещё не опубликован в реестре,
временно используйте `serversideup/php:8.4-fpm-nginx` (строка `FROM` в `docker/php/Dockerfile`).
В образ доустанавливаются `pdo_pgsql`, `pgsql`, `redis`, `gd`, `intl`, `bcmath`, `exif`,
`zip`, `sockets`, `pcntl` + Node 22/npm.

## Прод

Production Compose генерируется командой `php tools/bin/compose-prod --write`
из `apps/*/service.json`. Для проверки используйте
`php tools/bin/compose-prod --check`. Стек содержит 14 HTTP-ролей, 12 workers
и 11 schedulers. Console-команды запускаются в одноразовых контейнерах
через `make prod-artisan SERVICE=school ARGS="about"`.

Для каждого сервиса `tools/bin/image build <id>` собирает отдельный образ из
`docker/app.Dockerfile`. Подайте JSON-манифест с 14 immutable digest в
`tools/bin/release-admit`. Команда проверяет revision, owner, base provenance,
lockfile и свежий inventory с успешным `package:discover`. Флаг
`--out-bundle=<dir>` атомарно публикует каталог с `admitted.env` и
`receipt.json`. `make prod-config RELEASE_BUNDLE=<dir>` проверяет рендер,
SHA-256 env-файла, образы и логины ролей. Порядок подготовки файлов, секретов и базы описан
в инструкции по установке. [Производственное развёртывание](../docs/03_Dev/Installation.md#развёртывание)

Каждый сервис получает свой образ, ключ и том хранения. Владельцы используют
логины своих схем, а Admin и Student используют Redis. Student хранит
сессии в `storage/framework/sessions` на tmpfs. Все роли используют
read-only root, `cap_drop: [ALL]`, `no-new-privileges`, 90 секунд на остановку
и лимиты 1 CPU / 512M. PostgreSQL и Redis хранят данные на постоянных томах.
`make prod-doctor [SERVICE=<role>]` проверяет состояние контейнеров, healthcheck
и HTTP `/up`. Healthcheck workers и schedulers проверяет heartbeat. Production
wire URL используют HTTPS через TLS-прокси.

На provisioned базе `make prod-db-migrate` запускает `pgsql` и `redis`,
выполняет миграции всех owner-схем, готовит Platform scope levels и запускает
`tools/bin/release-catalogs platform` и `tools/bin/release-catalogs notifications`
с соответствующими допущенными образами. Затем он выполняет
`php tools/bin/db maintenance ai ai:ensure-partitions`. Регулярное создание
партиций выполняет отдельная maintenance job под `ai_maintenance`.
После подготовки `make prod-up` запускает или переключает приложения.
`make prod-deploy-code` выполняет всю последовательность. Compose использует
один проверенный снимок файлов релиза на протяжении каждого запуска Make.

Для отката укажите `RELEASE_BUNDLE` из checkout прежней ревизии
и выполните `make prod-up` после проверки
совместимости схем и каталогов. `community-realtime` заблокирован до
интеграции `laravel/reverb` в `apps/community`. Роль доступна только в
профиле `realtime` и при запуске завершается с кодом 78.

`bash tools/tests/compose-prod-hardening.sh` проверяет матрицу и настройки
ролей. QA и isolation запускаются через `docker/compose.tools.yaml`.

## Офлайн-оговорка

Сборка требует доступа к реестру: базовые образы `serversideup/php:8.5`, `postgres:16-alpine`,
`redis:7-alpine`, а также `apk`/`git` при сборке pgvector. Без сети `make build` не пройдёт —
это ограничение окружения, не конфигурации.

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

Hybrid A2 собирает отдельный закрытый source tree на runtime из immutable
Git revision и явного package receipt внутри Edufy. Сначала принимаются
composition/source/admission manifests, затем выполняются:

```bash
python3 scripts/hybrid/artifacts.py snapshot-packages --revision <commit> --output storage/hybrid/package-inputs
python3 scripts/hybrid/build-owner-artifact.py --revision <commit> --runtime school --package-inputs <receipt.json> --output storage/hybrid/A2/school
make image-contract EDUFY_ARTIFACT=storage/hybrid/A2/school
make image EDUFY_ARTIFACT=storage/hybrid/A2/school EDUFY_IMAGE=edufy/school:<revision>
```

Package archives остаются локальными build inputs; новый checkout должен
получить соответствующие проверенные bytes и receipt. Builder не обращается
к соседним checkout или historical `dist.url` path packages. Final Docker
stage наследует source-free PHP basis и копирует только owner artifact.
Текущий `compose.prod.yaml` сохраняет прежний single-image deployment layout;
hybrid rollout, окончательные образы/слои и release proof выполняются в D3.
Статические A2 image-contract checks не запускают БД или миграции.

`docker/compose.hybrid-tooling.yaml` использует уже установленный image ID
PHP 8.5.8 без сети. `EDUFY_A2_UID/GID` задают владельца; `EDUFY_A2_OUTPUT` —
отдельный output внутри Edufy. Исходники подключены readonly в `/app`, output
в `/app/storage/hybrid/a2-tooling`; unique Compose project завершается `down`.

## Офлайн-оговорка

Сборка требует доступа к реестру: базовые образы `serversideup/php:8.5`, `postgres:16-alpine`,
`redis:7-alpine`, а также `apk`/`git` при сборке pgvector. Без сети `make build` не пройдёт —
это ограничение окружения, не конфигурации.

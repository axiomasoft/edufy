# Спецификация 01 — Рантайм (PHP 8.6 + PostgreSQL 19), Packman `0.1.2` и Workspace-гейты

Эта спецификация задаёт точные, проверяемые правила модернизации окружения Edufy до **PHP 8.6 + PostgreSQL 19 + Packman `0.1.2` + `brick/math ^1.0`** с сохранением 14-сервисной изоляции (`12` owner-сервисов со своими схемами + `2` schema-less BFF: `admin`, `student`), 51-ролевой матрицы K1/K2 и воспроизводимых `composer.lock`.

> **Карта ролей сервисов (сверена с `apps/*/service.json`):**
> - **12 owner-сервисов с PG-схемой:** `platform`, `identity`, `files`, `school`, `government`, `commerce`, `community`, `ai`, `content`, `moderation`, `notifications`, **`public`** (`kind: "owner"`, модуль `Showcase`, PG-схема **`public_portal`**, потребитель K1).
> - **2 schema-less BFF (`db.schema: null`, `modules: []`):** `admin`, `student`.
> - **`apps/public` НЕ является schema-less BFF!**

---

## 1. Матрица совместимости и фактические ревизии 13 пакетных репозиториев (всего 15 локальных репозиториев с `edufy` и read-only `agelto`)

По результатам аудита локальных рабочих деревьев (`/home/vostrikov/projects/packages/*`, исторический предплановый снимок Edufy `6503d7ba6` — живой `EDUFY_BASE_SHA` всегда фиксируется динамически на preflight!, read-only Agelto `ef8eefcf`):

| Репозиторий | Текущая ветка / SHA в зеркале | Фактические субпакеты (`subdir` → `composer.json` `name`) | Текущий `php` | Текущий `axiomasoft/packman` | Требуемые действия в P0.4 / P4 |
|---|---|---|---|---|---|
| `packman` | `improve/ci-reliability-speed` `1732671cdb252f50a0338f83bdc413c1fb407354` | **`packages/core`** → `axiomasoft/packman`, `packages/plugins` → `axiomasoft/packman-plugins`, `packages/schema` → `axiomasoft/packman-schema`, `packages/panels` → `axiomasoft/packman-panels`, `packages/devtools`, `packages/filament`, `packages/modules`, `packages/testkit` | `^8.4` | — (`alias 0.1.x-dev`) | Базовый пин `v0.1.2` (НЕ `packages/packman` — каталог ядра называется **`packages/core`**!) |
| `tenant` | `improve/public-ci-and-isolation` `1eb4480d0121f4a23539a2f7ed1a67e105ae85de` | `packages/core` → `axiomasoft/tenant`, `packages/laravel` → `axiomasoft/tenant-laravel` *(запрещены: `packages/postgres`; `packages/panels` опционально только для `admin`)* | `>=8.4 <8.6` | `^0.1` | Поднять `php` → `>=8.4 <8.7` в P0.4 |
| `controllm` | *(создаётся в P2.1–P2.4; bridge в P4.6)* | `packages/contracts` → `axiomasoft/controllm-contracts` (consumers: `ai`, `commerce`, **`files`**), `packages/core` → `axiomasoft/controllm` (consumers: **`ai`, `commerce`** — `commerce` получает `axiomasoft/controllm` транзитивно через `axiomasoft/controllm-tariffler`!), **`packages/tariffler`** → `axiomasoft/controllm-tariffler` (consumer: `commerce`, **пинится ТОЛЬКО в `P4.6`** после merge `tariffler`!), `packages/testkit` → `axiomasoft/controllm-testkit` | `>=8.5 <8.7` | `^0.1.2` | Новый Packman 0.1.2 репозиторий (Spec 03; НЕ `packages/tariffler-bridge`; ядро называется строго `axiomasoft/controllm`!) |
| `vaulter` | `main` `20db86fb9ddd7aa5c764ac9e6d83339406020fdf` | `packages/core` → `axiomasoft/vaulter-core`, `packages/media` → `axiomasoft/vaulter-media`, `packages/drive` → `axiomasoft/vaulter-drive`, `packages/documents` → `axiomasoft/vaulter-documents`, `packages/azguard`, `packages/filament`, `packages/vaulter`, `packages/webhooks` | `>=8.4 <8.6` | `^0.1` | Поднять `php` → `>=8.4 <8.7` (P0.4) + `NodeDeletionGuard` (P3.1) |
| `vaulter-ai` | `main` `b1d90d2799b8e75ca94776724f5c20d3a07a98fe` | `packages/core` → `axiomasoft/vaulter-ai-core`, `packages/documents` → `axiomasoft/vaulter-ai-documents`, `packages/sheets` → `axiomasoft/vaulter-ai-sheets`, `packages/collaboration` → `axiomasoft/vaulter-ai-collaboration`, `packages/agentools` → `axiomasoft/vaulter-ai-agentools`, `packages/laravel-ai` → `axiomasoft/vaulter-ai-laravel-ai` | `>=8.4 <8.6` | *(через `vaulter-core`)* | Поднять `php` → `>=8.4 <8.7` + исправить безусловный `loadMigrationsFrom()` в `OfficeServiceProvider` и `DocumentsAiServiceProvider` (P0.4) |
| `vaulter-collaboration` | `main` `7ceaa0ff6729d3ab4ba2f3deba7ae4d99a04f711` | `packages/collaboration` → `axiomasoft/vaulter-collaboration` | `>=8.4 <8.6` | `^0.1` | Поднять `php` → `>=8.4 <8.7` (P0.4; сайдкар Node 26 + `libatomic1`) |
| `vaulter-editor-pro` | `main` `070d9f6c46803e92bcca0467c53a57821df782ac` | `packages/exchange` → `axiomasoft/vaulter-editor-pro-exchange`, `packages/review` → `axiomasoft/vaulter-editor-pro-review` | `>=8.4 <8.6` | `^0.1` | Поднять `php` → `>=8.4 <8.7` (P0.4) |
| `vaulter-sheets` | `main` `5cf7cf4fc0a50d8631270803ba6e9812b10bb0cc` | `packages/sheets` → `axiomasoft/vaulter-sheets` | `>=8.4 <8.6` | `^0.1` | Поднять `php` → `>=8.4 <8.7` (P0.4) |
| `tariffler` | `work/E2.1` `c3e708361aa1d06379781479d4985f1f4de5bccc` + `tariffler-E3.1` (**`work/E4.2` `fe81c18720a7f2e4c3b6c3749b2927007911cae3`** — предками уже являются `work/E3.3` `01d1d819` и `work/E3.4` `bddbbc8`, а `SeatOccupancy.php`, D5 window close и E4.2 S11 уже закоммичены; оба каталога — worktree ОДНОГО git-репо!) | После объединения веток в `P4.1`: `packages/core` → `axiomasoft/tariffler`, `packages/sponsorship` → `axiomasoft/tariffler-sponsorship`, `packages/quotas` → `axiomasoft/tariffler-quotas` | `>=8.4 <8.6` | `^0.1.2` | **Критично:** в `P0.4` использовать **две раздельные ветки** (`chore/php86-pg19-compat-e2` от `c3e70836...` и `chore/php86-pg19-compat-e3` от `fe81c187...`) и зафиксировать их результирующие 40-hex коммиты как **`TARIFFLER_E2_COMPAT_SHA`** (`!= c3e70836...`) и **`TARIFFLER_E3_COMPAT_SHA`** (`!= fe81c187...`). В `P4.1` объединить ОБЕ compat-ветки в единый `main` с гейтом `git merge-base --is-ancestor` по **результирующим compat SHA** (а не по базовым SHA!), выводя оставшуюся дельту из живого `git diff work/E2.1..work/E4.2`. Поднять `php` → `>=8.4 <8.7`, перевести `scripts/with-postgres.sh` на PG 19, убрать эмуляцию `8.4.0`, исправить `loadMigrationsFrom()` во всех 3 провайдерах (`Core`, `Sponsorship`, `Quotas`) |
| `billium` | `main` `4eec4883148da97310d3c8186dc9558a10386b9a` | `packages/contracts` → `axiomasoft/billium-contracts`, `packages/core` → `axiomasoft/billium-core`, `packages/server` → `axiomasoft/billium-server`, `packages/testkit` → `axiomasoft/billium-testkit` | `^8.6` | `^0.1` / `^0.1.1` | Уже на PHP 8.6 + PG 19; в P4.3: owner-schema поддержка (убрать хардкод `public.billium_*` и `RuntimeGrants::OBJECT`), `unit='credit'`, закрывающие документы |
| `commerz` | `main` `0113fa6b307cde9fb79cdc6142d4dfe2bff552a9` | `packages/core` → `axiomasoft/commerz`, `packages/{catalog,pricing,promotions,sales,stored-value,subscriptions,b2b,inventory,shipping}` → `axiomasoft/commerz-*` | `>=8.4 <8.7` | `^0.1.1` | Добавить `|| ^1.0` к `brick/math` (сохраняя тесты старой ветки и добавляя установку с принудительным `brick/math:1.0.x`) + multi-seller split (P4.4) |
| `chatom` | `main` `90f17f453c8a420912117b4c62c0064376e88137` | `packages/core` → `axiomasoft/chatom` (**версия `1.0.0`**!), `packages/{forum,poll,voice-message,attachments,webhooks,testkit}` → `axiomasoft/chatom-*` (`1.0.0`, требуют `axiomasoft/chatom: ^1.0` и `axiomasoft/packman-panels: ^0.1`) | `>=8.4 <8.6` | `^0.1` | Поднять `php` → `>=8.4 <8.7` (P0.4); в `private-packages.json` задать `version: "1.0.0"`! |
| `sockit` | `main` `cdfc50ddf2e0547fda5e6396334698cb5532c9ec` | `packages/core` → `axiomasoft/sockit`, `packages/{posts,reactions,groups,testkit}` → `axiomasoft/sockit-*` | `^8.4` (`testkit`: `<8.6`) | `^0.1` | Поднять `testkit` `php` → `>=8.4 <8.7` (P0.4) + `readMany`/`erase`/non-public schema (P4.5) |

> **Примечание о существующих пинах Edufy:** `azguard-private` (`axiomasoft/azguard`) и `agentools-platform` (`agentools/platform-core`, `agentools/sdk`) сохраняются в `architecture/manifests/private-packages.json` со своими проверенными пинами; `not_yet_required` очищается при подключении `sockit` в `P8.3`.

---

## 2. Точная поверхность апгрейда PHP 8.5 → PHP 8.6 и Docker-таргетов в Edufy

### 2.1 Генератор сервисов и 14 `apps/*/composer.json`
1. `tools/bin/new-service`:
   - Заменить базовый constraint `'php' => '~8.5.0'` на `'php' => '~8.6.0'`.
   - **Транзитивное замыкание path-репозиториев (обязательное исправление P0.3/P1.1):** генератор обязан собирать private path-репозитории не только из прямых зависимостей `modules/<service>/*/composer.json`, но и **транзитивно** из шасси (`packages/*/composer.json`, в частности `edufy/runtime` → `axiomasoft/tenant`, `axiomasoft/tenant-laravel`, `axiomasoft/packman` — для **всех 14 приложений**) и из транзитивных зависимостей самих приватных пакетов (например `vaulter-drive` → `vaulter-core`, `packman`, `packman-plugins`, `packman-schema`).
   - **Явная версия каждого подпакета (`options.versions`):** вместо зашитого `INTERNAL_VERSION = 'dev-main'` генератор читает поле `version` конкретного подпакета из `architecture/manifests/private-packages.json` (например `0.1.2` для `axiomasoft/packman*`, **`1.0.0`** для `axiomasoft/tenant*`, `vaulter-*` и **`axiomasoft/chatom*`** [обязательно `1.0.0`, т.к. `chatom-forum`/`poll`/`voice-message` требуют `axiomasoft/chatom: ^1.0`!], `0.1.0` для `tariffler*`/`billium*`/`commerz*`/`controllm*`/`sockit*`) и прописывает его в `options.versions[<pkg>]`. Это устраняет конфликт `dev-main` с ограничениями `^0.1.2` и `^1.0` без ослабления стабильности!
   - Проверять для каждого подпакета, что `$serviceId` входит в allowlist `consumers` этого подпакета (или репозитория) в `private-packages.json`.
   - Для **`apps/admin`** и **`apps/student`**: перенести `"edufy/wire": "dev-main"` из `require-dev` в production **`require`** (в обоих `composer.json`, `composer.lock` и шаблоне `tools/bin/new-service`!). Канонический PSR-4 для `apps/admin`: **`"App\\": "src/"`** + провайдер **`App\Providers\AdminBffServiceProvider`** в `apps/admin/src/Providers/AdminBffServiceProvider.php` (чтобы `tools/bin/isolation admin` сканировал `apps/admin/src` с `.phpstan.scanned_php_files > 0`).
   - Обеспечить совместимые path-репозитории и для самостоятельной установки `packages/runtime/vendor` (`packages/runtime/composer.json` ссылается на `../../.private/packman/packages/core`, `../../.private/tenant/packages/core`, `../../.private/tenant/packages/laravel` с теми же версиями).
2. `tools/tests/new-service-check-readonly.php`: обновить фикстуры на `'php' => '~8.6.0'` и новые `options.versions`.
3. Все 14 `apps/*/composer.json`: обновить через `php tools/bin/new-service --write` (или `php tools/bin/new-service <svc> --force`; НЕ ручным редактированием `bootstrap/providers.php`!), проверить `php tools/bin/new-service --check` (0 diff при повторной генерации!).
4. **Обновление `composer.lock` — явный адресный шаг Composer (НИКОГДА `composer update --lock` при добавлении новых пакетов!):** `tools/bin/new-service` регенерирует только `composer.json` и `bootstrap/providers.php`. При добавлении новых пакетов в `composer.json` команда `composer update --lock` **СТРОГО ЗАПРЕЩЕНА** (она не разрешает новые зависимости и падает/оставляет неполный lock!). Всегда выполняется явное адресное разрешение с перечислением добавленных пакетов и `--with-all-dependencies`, за которым следует чистая проверка `install --no-dev`:
   ```bash
   set -euo pipefail
   # Пример: NEW_PKGS=(axiomasoft/controllm axiomasoft/controllm-contracts ...)
   COMPOSER_MIRROR_PATH_REPOS=1 composer --working-dir="apps/${SVC}" update "${NEW_PKGS[@]}" --with-all-dependencies --no-interaction
   composer --working-dir="apps/${SVC}" install --no-interaction --no-dev
   ```
   Затем проверить `W4`, `W6`, `W7`, `W10` и `bash tools/tests/lock-branch-independence.sh`.

### 2.2 Точные Docker-таргеты (`docker/php/Dockerfile`) и расширения
Фактический `docker/php/Dockerfile` имеет ровно **4 таргета**:
1. **`runtime`**:
   - `FROM serversideup/php:8.6-fpm-nginx@sha256:<verified-digest> AS runtime`
   - Расширения PHP (`install-php-extensions`): `intl bcmath gd exif sockets pcntl pdo_pgsql pgsql zip` + **`sodium`** (`ext-sodium` обязателен для envelope-шифрования `Vaulter` `SegmentedSecretStreamCipher`!).
2. **`node`**:
   - `FROM node:26.13.1-bookworm-slim@sha256:<verified-digest> AS node`
   - В `node` и `development` (для sidecar-процессов `Vaulter` Collaboration/Editor/Sheets и нативных Node-аддонов) гарантировать наличие системной библиотеки **`libatomic1`** (`apt-get install -y --no-install-recommends libatomic1`).
3. **`application`**:
   - `FROM runtime AS application` (production artifact stage; `APP_ENV=production APP_DEBUG=false PHP_OPCACHE_ENABLE=1 AUTORUN_ENABLED=false`).
4. **`development`** *(целевой default-таргет, НЕ `dev`!)*:
   - `FROM runtime AS development` — копирует `node`, `npm`, `npx` и `libatomic1` из таргета `node`.

| Файл | Точное изменение | Точная проверка |
|---|---|---|
| `docker/php/Dockerfile` | Таргеты `runtime` (PHP 8.6 + `ext-sodium`), `node` (`node:26.13.1-bookworm-slim` + `libatomic1`), `application`, `development` | Собрать `runtime`, `node`, `development` (и smoke `application` через `tools/bin/image`); проверить `php -v` (`8.6.*`), `php -m` (все 10 расширений включая `sodium`, `bcmath`, `pdo_pgsql`), `node -v` (`v26.13.1`) и `ldd` для `libatomic.so.1` |
| `tools/bin/image` | Обновить базовый digest `serversideup/php:8.6-fpm-nginx@sha256:<digest>` | `php tools/bin/image build commerce --dry-run` (или smoke build) |
| `tools/bin/isolation` | `PHP_VERSION_ID >= 80600 ? PHP_BINARY : 'php8.6'` + проверки из §4.3 | `php tools/bin/isolation commerce` |
| `docker/Makefile`, `tools/tests/k1-canonical-reference.sh`, `tools/tests/k2-binding.sh` | Fallback-бинарник `php8.5` → `php8.6` | `make -n -f docker/Makefile`; прогон K1 и K2 на PG 19 |
| `.github/workflows/{tests,docs}.yml` | Обновить активные ключи `php-version: '8.5'` → `'8.6'` и образы PG16 → PG19 | Проверять только активные YAML-значения (`php-version:`, `image:`, `FROM`), а не исторические комментарии/названия шагов или `tools/bin/legacy-baseline`! |

---

## 3. Точная поверхность апгрейда PostgreSQL 16 → PostgreSQL 19

### 3.1 Разделение точки монтирования Docker и `data_directory` в PostgreSQL 18+/19 (`A2 #43`)
- **Было (PG 16):** volume/tmpfs монтировался в `/var/lib/postgresql/data`, совпадая с `PGDATA`.
- **Стало (PG 19):**
  - **Точка монтирования Docker Compose volume/tmpfs:** **`/var/lib/postgresql`** (НЕ `/var/lib/postgresql/data`!).
  - **`PGDATA` / фактический `data_directory` кластера:** `PGDATA` остаётся незаданным (дефолт образа `/var/lib/postgresql/19/docker`) либо явно задан как **`/var/lib/postgresql/19/docker`** — **НИКОГДА не задавать `PGDATA=/var/lib/postgresql`!**
  - В обеих версиях compose проверяются **раздельно**: (а) volume target === `/var/lib/postgresql`, (б) SQL `SHOW data_directory;` соответствует `^/var/lib/postgresql/19/`.

### 3.2 Обязательные файлы и ДВА вызова `compose-prod`
1. `tools/bin/compose-prod`:
   - Заменить образ на digest-pinned `pgvector/pgvector:pg19@sha256:<verified-digest>` (либо зафиксированный digest из `docker/postgres/Dockerfile` на базе `postgres:19-alpine` + `pgvector >= v0.8.1`).
   - Обновить target volume: `/var/lib/postgresql/data` → **`/var/lib/postgresql`**.
   - **Обязательны ОБА вызова регенерации и ОБЕ проверки:**
     ```bash
     php tools/bin/compose-prod --write
     php tools/bin/compose-prod --write --files
     php tools/bin/compose-prod --check
     php tools/bin/compose-prod --check --files
     ```
     (`compose-prod --write` без `--files` обновляет только `compose.prod.yaml` и оставляет `compose.prod.files.yaml` на PG 16!)
2. `tools/tests/compose-prod-hardening.sh`: обновить ожидаемый PG19 digest и mount target `'/var/lib/postgresql'` для обоих compose-файлов.
3. `docker/compose.tools.yaml` и `tools/bin/lib/suite-preflight.php`: посимвольно единый PG19 digest и tmpfs target `/var/lib/postgresql`.
4. `compose.yaml`, `docker/compose.baseline.yaml`, `docker/postgres/Dockerfile`, `.github/workflows/tests.yml`.
5. В каждом PG-тесте фиксировать фактический `SHOW server_version_num` (`>= 190000`), digest запущенного контейнера и персистентность данных после перезапуска контейнера БД.

### 3.3 Разделение путей: Clean Install vs Миграция существующего production-кластера PG 16 → PG 19
Простая замена образа контейнера и точки монтирования существующего PG 16 volume **не конвертирует бинарный формат кластера** и приведёт к отказу старта или потере данных. Поэтому фиксируются два раздельных регламента:

1. **Greenfield / чистая установка (`db-clean-install.sh`, одноразовые и новые окружения):**
   - Новый пустой том монтируется в `/var/lib/postgresql`.
   - Прогоняется `TEST_RUN_ID=pg19_check bash tools/tests/db-clean-install.sh` (все 15 семейств проверок **C1–C15**, расширения `btree_gist` и `vector` в `public`, 51 роль, `db verify` V1–V6, `db matrix`, K1, K2, C10 reset/remigrate).
2. **Существующий production-кластер PG 16 → PG 19 (обязательный runbook обновления):**
   - **Шаг 1 (Freeze & Snapshot):** остановить writer-приложения (`http`/`worker`/`scheduler`), выполнить контрольную точку `CHECKPOINT;` и неизменяемый snapshot/резервную копию PG 16 тома (`pg16_data_backup`), **не изменяя** исходный PG 16 volume.
   - **Шаг 2 (Upgrade в НОВЫЙ том PG 19 с сохранением ролей и 3-уровневых ACL, `A3 #6`, `A5 #6`, `A5 #7`):**
     - Вариант A (рекомендуемый для zero-corruption переиндексации collation/vector): `pg_dumpall --roles-only` (все 51 роль, membership и пароли) + `pg_dump --format=custom` с PG 16 (**НЕ передавать `--no-acl`** — database/schema/relation ACL MUST сохраняться!) → инициализация прав WAL-тома (`chown -R postgres:postgres /wal_archive && chmod 0700 /wal_archive` тем же образом PG 19) → чистая инициализация нового тома PG 19 (mount `/var/lib/postgresql`, `data_directory` `/var/lib/postgresql/19/...`, `archive_mode=on`), восстановление ролей + **`pg_restore --create -d postgres`** (БЕЗ ручного `CREATE DATABASE`, чтобы восстановился `pg_database.datacl` вкл. отзыв `PUBLIC CONNECT/TEMPORARY`!) → **двумя раздельными вызовами `psql -c`**: `psql -c 'REINDEX DATABASE ...;'`, затем `psql -c 'ANALYZE;'` (`REINDEX DATABASE` нельзя совмещать с `ANALYZE` в одной транзакции `-c`, `A4 #7`!).
     - Вариант B (для крупных БД): `pg_upgrade --check`, затем `pg_upgrade` из read-only копии PG 16 data-dir в новый каталог PG 19 (`/var/lib/postgresql/19/docker`) с проверкой версий shared libraries (`pgvector`).
   - **Шаг 3 (Пост-миграционная верификация реальным CLI `tools/bin/db` НЕПОСРЕДСТВЕННО на восстановленной БД PG 19, `A3 #6`, `A4 #7`, `A5 #6`):**
     - Сверить `SHOW server_version_num` (`>= 190000`), `SHOW data_directory` (`^/var/lib/postgresql/19/`), версии расширений (`pg_extension`), контрольные суммы/количества строк всех 12 owner-схем, владельцев таблиц/функций (`pg_tables`/`pg_proc`), сохранность pre-cutover sentinel-строки и **СНАЧАЛА (СТРОГО ДО `php tools/bin/db grants all`!) сравнить полный 3-уровневый снимок ACL (`pg_database.datacl` + `pg_namespace.nspacl` + `pg_class.relacl`) PG 16 vs восстановленной PG 19** (`0` расхождений — доказывает нативное сохранение database-, schema- и relation-level ACL при `pg_restore --create`!).
     - Запустить реальный CLI `tools/bin/db` **напрямую против самой восстановленной БД PG 19** (у `grants` НЕТ флага `--check`, а `verify` ВСЕГДА требует `--catalog=<file>`!), а после `db grants all` повторно сверить 3-уровневый diff ACL (`0` расхождений — идемпотентность):
       ```bash
       set -euo pipefail
       php tools/bin/db catalog --out="$LOG_DIR/restored-pg19-catalog.json"
       php tools/bin/db verify --catalog="$LOG_DIR/restored-pg19-catalog.json" --out="$LOG_DIR/restored-pg19-verify.json"
       php tools/bin/db grants all
       php tools/bin/db matrix --out="$LOG_DIR/restored-pg19-matrix.json"
       ```
   - **Шаг 4 (Разделённый протокол отката + учебный forward-recovery PG 19 после пост-cutover записи, `A3 #6`, `A4 #7`, `A5 #6`, `A5 #7`):**
     - **Pre-write cutover rollback** *(до включения app-писателей на PG 19)*: мгновенный возврат на нетронутый read-only PG 16 volume (`/var/lib/postgresql/data`) и образ PG 16 с нулевой потерей данных (`0 data loss`), последующий `db catalog` + `db verify --catalog` + `db matrix`.
     - **Post-write cutover recovery** *(после того как writers зафиксировали хотя бы одну транзакцию на PG 19)*: переключение обратно на устаревший том PG 16 **привело бы к потере пост-cutover записей и КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО!** Единственно допустимый путь — **forward recovery на PG 19** из бэкапа PG 19 + архива WAL (либо заранее подготовленная обратная логическая репликация).
     - **Обязательный исполняемый учебный прогон в `P0.2` (4 фазы):**
       1. Поднять **реальный PG 16** (`pgvector/pgvector:pg16` / `postgres:16-alpine` + `pgvector`), выполнить `tools/bin/db provision` + `tools/bin/db migrate` для всех 12 реальных owner-схем Edufy и записать pre-cutover sentinel-строку (`42`) в реальную owner-таблицу (`school.org_school_types`).
       2. Снять `pg_dumpall --roles-only` + `pg_dump -Fc` (без `--no-acl`) с PG 16, проинициализировать права `/wal_archive` (`chown -R postgres:postgres && chmod 0700` тем же образом PG 19) и восстановить ОБА артефакта в **PG 19** (`/var/lib/postgresql`, `data_directory` `^/var/lib/postgresql/19/`) через **`pg_restore --create -d postgres`** (БЕЗ ручного `CREATE DATABASE`!), выполнив `REINDEX DATABASE` и `ANALYZE;` двумя раздельными вызовами `psql -c`.
       3. Сравнить полный 3-уровневый снимок ACL (`pg_database.datacl` + `pg_namespace.nspacl` + `pg_class.relacl`) PG 16 vs восстановленной PG 19 **ДО `db grants all`** (`0` расхождений!), затем запустить `tools/bin/db catalog`, `tools/bin/db verify --catalog=...`, `tools/bin/db grants all` (+ повторный 3-уровневый diff ACL = `0`) и `tools/bin/db matrix` **напрямую против восстановленной БД PG 19** (доказывая перенос каталога, 51 роли, ACL и sentinel-строки `42` из PG 16 в PG 19!).
       4. Снять базовый бэкап PG 19 (`pg_basebackup`), зафиксировать подтверждённую пост-cutover запись (`99`) на PG 19 в **отдельном закоммиченном `psql -c`**, затем выполнить `WAL_FILE=$(psql -tAc "SELECT pg_walfile_name(pg_switch_wal());")` + `psql -c "CHECKPOINT;"`, **дождаться в ограниченном цикле непустого файла `/wal_archive/$WAL_FILE` (`test -s`)** ДО уничтожения primary PG 19, **полностью уничтожить и пересоздать** целевой инстанс PG 19, выполнить **forward restore на PG 19** из бэкапа/WAL PG 19 и проверить, что **`99` ВОССТАНОВЛЕНА на PG 19** (при этом на замороженном старом томе PG 16 запись `99` отсутствует!).

---

## 4. Единая политика `Packman 0.1.2`, `private-packages.json` и архитектурные гейты

### 4.1 Верификация checkouts в `tools/bin/fetch-private` (без противоречий)
Целевой overlay: [examples/manifests/private-packages.target.json](../examples/manifests/private-packages.target.json).
В `tools/bin/fetch-private` строго разделяются **пять независимых условий** и **два режима источника**:

| Условие | Обязательное поведение `fetch-private` | Код выхода |
|---|---|---|
| **1. Выход пути за `EDUFY_PRIVATE_LOCAL_ROOT`** (symlink/path traversal `..`) | Немедленный отказ до вызова `git` (`realpath` обязан начинаться с `realpath($localRoot).'/'`) | `1` |
| **2. Отсутствующий объект `commit` в локальном зеркале** (`git cat-file -e <commit>^{commit}` != 0) | В offline-режиме (`EDUFY_PRIVATE_LOCAL_ROOT` задан без `--allow-remote-fallback`) — **жёсткий отказ** (никакого молчаливого похода в сеть!). При явном `--allow-remote-fallback` — запрос по `url` + `token_env` | `1` (offline) |
| **3. Грязный исходный worktree в `<local_root>/<repo>`** (`git status --porcelain` != `""`) | Клонирование по точному SHA объекта `commit` изолировано от незакоммиченных правок источника, НО по умолчанию при `EDUFY_PRIVATE_LOCAL_ROOT` выводится предупреждение в `stderr`, а при `--strict-clean-source` (обязательно в CI/релизных гейтах!) — **жёсткий отказ**, чтобы исключить путаницу с незакоммиченным upstream-кодом | `0` (warn) / `1` (`--strict-clean-source`) |
| **4. Неверный `HEAD` в `.private/<id>`** (`git rev-parse HEAD !== commit`) | Отказ в `--check`; пересоздание/checkout точного `commit` при fetch | `1` (`--check`) |
| **5. Грязный результирующий checkout `.private/<id>`** (`git status --porcelain` != `""`) или несовпадение пары `(subdir, name)` в `.private/<id>/<subdir>/composer.json` | **Жёсткий отказ** как в `--check`, так и сразу после fetch! Каждая пара `(subdir, name)` и `version` сверяется с реальным `composer.json` внутри `.private/<id>/<subdir>/` | `1` |

> **Разрешение противоречия offline vs remote и CLI `--only` (`B2 #49`):** если `EDUFY_PRIVATE_LOCAL_ROOT` задан, `fetch-private` работает в **строго offline-режиме** (без автоматического fallback на GitHub — это делает негативные тесты детерминированными). Fallback на GitHub включается **только** либо когда `EDUFY_PRIVATE_LOCAL_ROOT` не задан (CI), либо явным флагом `--allow-remote-fallback`. Опция выборочной выгрузки принимает **строго один** параметр через запятую: `--only=tariffler,controllm` (НИКОГДА повторяющийся `--only=a --only=b`!).

### 4.2 Запрет авто-миграций пакетов (`S21`) — Конфиг + Upstream-фиксы
Выставление `config()->set('packman.schema.auto_load_migrations', false)` в `RuntimeServiceProvider::register()` (используя уже вычисленный `$schema !== null` ДО бута провайдеров пакетов) является **необходимым, но недостаточным** условием: аудит исходников показал **5 провайдеров**, которые вызывают `$this->loadMigrationsFrom(...)` безусловно, игнорируя этот флаг!

**Обязательные upstream-правки (в P0.4 / P4.1) — guard `if (config('packman.schema.auto_load_migrations', false) === true)`:**
1. `tariffler/packages/core/src/TarifflerServiceProvider.php`
2. `tariffler/packages/sponsorship/src/SponsorshipServiceProvider.php`
3. `tariffler/packages/quotas/src/QuotasServiceProvider.php`
4. `vaulter-ai/packages/core/src/OfficeServiceProvider.php`
5. `vaulter-ai/packages/documents/src/DocumentsAiServiceProvider.php`

**Контрольный тест (`S21`):** загрузить реальные сервис-провайдеры пакетов в тесте owner-приложения и проверить `app('migrator')->paths()` — ни один путь внутри `vendor/axiomasoft/*` или `.private/*` НЕ имеет права присутствовать в списке путей Laravel `Migrator`; все пакетные объекты устанавливаются строго однократно через owner wrapper-миграцию с `OwnerAdmission::require('<service>.migrations.execute')` и декларируются в `architecture/manifests/data-ownership.json` (проверки `db verify` V1 и V5).

**Первичные vs генерируемые артефакты (W8):**
- Ручное редактирование `apps/*/bootstrap/providers.php` и `architecture/manifests/modules.json` **запрещено**.
- Первичные изменения вносятся только в `modules/<service>/<Module>/composer.json`, `apps/<service>/service.json`, `architecture/manifests/private-packages.json` и `architecture/manifests/data-ownership.json`, после чего запускаются `php tools/bin/new-service --write` и `php tools/bin/workspace manifest --write` и проверяется нулевой diff при повторном запуске (`new-service --check`, `workspace check` W8).

### 4.3 Усиление `tools/bin/isolation`, `composer.lock` allowlist и Deptrac
Одно лишь добавление namespace-префиксов в таблицу атрибуции `tools/bin/isolation::$ownerOf` лишь меняет подпись диагностики для *неизвестных* классов и **не ловит** чужой пакет, который реально установился в `vendor/`! Поэтому в `P0.3` добавляются **три реальных механизма контроля**:

1. **Проверка `composer.lock` / `vendor/composer/installed.json` против per-service allowlist (`tools/bin/isolation` + `tools/tests/isolation-gate.php`):**
   - Для каждого сервиса `<svc>` проверяется, что **все** установленные пакеты `axiomasoft/*` и `agentools/*` в `apps/<svc>/composer.lock` разрешены для `<svc>` в `private-packages.json` (на уровне конкретного субпакета!):
     - `axiomasoft/tenant`, `axiomasoft/tenant-laravel`, `axiomasoft/packman` → все 14 сервисов (через `edufy/runtime`); **`axiomasoft/tenant-postgres` ЗАПРЕЩЁН во всех 14 сервисах**!
     - `axiomasoft/packman-plugins`, `axiomasoft/packman-schema` → сервисы с Packman-пакетами (`files`, `commerce`, `community`, `ai`, **`admin`** — `admin` обязателен как потребитель `packman-schema` из-за `packman-panels`, `A2 #12`!); `axiomasoft/packman-panels` → `admin`, `commerce` (транзитивно через `commerz`), `community` (транзитивно через `chatom`).
     - `axiomasoft/billium-*`, `axiomasoft/tariffler*`, `axiomasoft/commerz*`, `axiomasoft/controllm-tariffler` (путь **`packages/tariffler`**, пин ТОЛЬКО в `P4.6`!) → **ТОЛЬКО `apps/commerce`**.
     - `axiomasoft/controllm` → **`apps/ai` и `apps/commerce`** (в `commerce` разрешается транзитивно через `axiomasoft/controllm-tariffler`, `A3 #7`!); `axiomasoft/controllm-contracts` → **`apps/ai`, `apps/commerce` и `apps/files`** (для `P3.5` `vaulter-ai` `EdufyControLlmPort`, `A2 #13`!).
     - `axiomasoft/vaulter-*` → **ТОЛЬКО `apps/files`**.
     - `axiomasoft/chatom*` (версия **`1.0.0`**!), `axiomasoft/sockit*`, `laravel/reverb` → **ТОЛЬКО `apps/community`**.
     - `axiomasoft/azguard*` → `identity`, `school`, `government`, `admin` (согласно `private-packages.json`).
   - Любой незадекларированный `axiomasoft/*` пакет в `composer.lock` любого из 14 приложений даёт **exit 1**!
2. **Атрибуция, запрет импорта внешних пакетных namespace и корректные Bash-гейты (`A2 #42`, `B2 #51`):**
   - В `tools/bin/isolation` добавить атрибуцию `Packman\`, `Tenant\`, `Vaulter\`, `ControLLM\`, `Tariffler\`, `Billium\`, `Commerz\`, `SocKit\`, `Chatom\`, `AzGuard\` и правило PHPStan/Deptrac:
     - Слои `modules/*/*/src/Domain/**` и `modules/*/*/src/Application/**` **НЕ имеют права** импортировать классы из `Billium\*`, `Tariffler\*`, `Commerz\*`, `Vaulter\*`, `SocKit\*`, `Chatom\*` и `ControLLM\*` (кроме явно разрешённых чистых DTO `ControLLM\Contracts\Data\*` в `AiCore` при необходимости, предпочтительно через host port в `src/Application/Ports/`).
     - Все адаптеры пакетов живут строго в `modules/*/*/src/Infrastructure/<Package>/`.
   - **Обязательный шаблон для всех Bash-гейтов (`P0.1`..`P9.4`):** каждый скрипт/сниппет **обязан начинаться с `set -euo pipefail`** (чтобы `cmd | tee` не скрывал ненулевой код возврата!), проверки запрещённых вхождений оформляются через явный `if grep ...; then echo "FAIL" >&2; exit 1; fi`, а отбор production PHP-файлов Edufy использует **двухуровневый glob** с проверкой ненулевого числа файлов:
     ```bash
     mapfile -t PROD_PHP < <(git ls-files -- 'modules/*/*/src/*.php' 'modules/*/*/src/**/*.php' 'apps/*/src/*.php' 'apps/*/src/**/*.php')
     test "${#PROD_PHP[@]}" -gt 0 || { echo "FAIL: 0 production PHP files matched" >&2; exit 1; }
     ```
3. **Проверка пар слоёв `Application → Infrastructure`:**
   - Deptrac (`tools/deptrac/layers.yaml`) проверяет, что число нарушений `Application → Infrastructure` (и всех прочих запрещённых пар) строго `<= baseline` (**0 новых пар** в `tools/deptrac/baseline.yaml`).

### 4.4 Обязательный режим `tools/bin/contracts compat` (`EDUFY_BASE_SHA` и канонический `jq`-гейт, `A2 #10`, `B2 #7`)
Запуск `php tools/bin/contracts compat` без `--base-dir` (при отсутствии базового дерева) возвращает `{"base": null, "note": "no N-1 contracts at base: nothing to compare"}` — это **ложный PASS**. Напротив, **успешный** запуск `php tools/bin/contracts compat --base-dir=<dir>` **НЕ содержит ключа `"base"`** (`{"command":"compat","base_operations":103,"compared_operations":103,"added_operations":0,"base_events":58,"compared_events":58,"breaking":0,"waived":0,"errors":0}`)!

Для всех задач и фаз, меняющих контракты, используется единая переменная окружения **`EDUFY_BASE_SHA`** (НИКОГДА `PACKS_INT_BASELINE_SHA`!) и **замороженный канонический `jq`-гейт** + sidecar `compat-meta.json`:
```bash
set -euo pipefail
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded at Hydrogen preflight}"
BASE_DIR="storage/hybrid/packs-int/base-contracts-${EDUFY_BASE_SHA}"
rm -rf "$BASE_DIR" && mkdir -p "$BASE_DIR"
git archive "${EDUFY_BASE_SHA}" contracts | tar -x -C "$BASE_DIR" --strip-components=1
test -d "$BASE_DIR/_shared" || { echo "MISSING _shared in N-1 base" >&2; exit 1; }
php tools/bin/contracts compat --base-dir="$BASE_DIR" --out="storage/hybrid/packs-int/compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' \
  "storage/hybrid/packs-int/compat.json"
jq -n --arg base_sha "$EDUFY_BASE_SHA" --arg base_dir "$BASE_DIR" \
  '{edufy_base_sha: $base_sha, base_dir: $base_dir}' \
  > "storage/hybrid/packs-int/compat-meta.json"
```
Для любых расширяемых HTTP-ответов (например `commerce.reservations.*` — где v1 остаётся 100% неизменным, а новые операции вынесены в `reserve_v2`/`capture_v2`/`refund_v2`/`status_v2`, и `school.structure.read`) обязателен отдельный контрактный тест **старого N-1 потребителя против нового N владельца**.

### 4.5 Тестовый раннер для `packages/runtime` (без несуществующего `--suite unit`)
В `tools/bin/test` для пакета `runtime` зарегистрирован **только** `--suite pgsql` (`packages/runtime/phpunit.pgsql.xml`, каталог `tests-pgsql/`). Вызова `tools/bin/test package runtime --suite unit` **не существует**!
- **Unit-тесты `packages/runtime`:** кладутся в `packages/runtime/tests/` и запускаются локальным конфигом `packages/runtime/phpunit.xml`:
  ```bash
  (cd packages/runtime && vendor/bin/phpunit -c phpunit.xml)
  ```
- **PostgreSQL-тесты `packages/runtime` (в т.ч. `EdufyTenantContextFacility` + `ConnectionHygiene` + `TenantSqlGuard` на PG 19):** кладутся в **`packages/runtime/tests-pgsql/`** (НЕ в `tests/Integration`!) и запускаются через штатный раннер:
  ```bash
  php tools/bin/test package runtime --suite pgsql
  ```

### 4.6 Разделение артефактов `context-pack` и логов прогона
- `php tools/bin/context-pack <Module>` штатно пишет контекст в `.context/<Module>/` (или в путь, заданный `--out`).
- Логи выполнения команд, отчёты `isolation`, `compat`, `suite --batch` и `db-clean-install.sh` (`DB_TEST_OUT=...`) всегда пишутся строго вне деревьев пакетов — в `storage/hybrid/packs-int/<TASK_ID>/`.

---

## 5. Выравнивание `brick/math`, PHP 8.6 и PG 19 в локальных пакетах (`P0.4`, строго ПОСЛЕ `P0.3`!)

> **DAG Фазы 0 (`A2 #44`):** `P0.4` **явно зависит от `P0.3`** (НЕ выполняется параллельно с `P0.3`!), поскольку `P0.4` валидирует свои ветки `php <8.7` / `brick/math ^1.0` с помощью правил `fetch-private` + `new-service` + `private-packages.json`, внедрённых в `P0.3`.

| Репозиторий | Обязательные изменения | Реальная команда проверки (проверять `PHP_VERSION` >= 8.6 и `server_version_num` >= 190000!) |
|---|---|---|
| `tenant` | `composer.json`, `packages/*/composer.json`: `php >=8.4 <8.7` | `composer update --no-interaction` + `vendor/bin/pest` + `vendor/bin/phpstan analyse` на PHP 8.6 |
| `vaulter` | `composer.json`, `packages/*/composer.json`: `php >=8.4 <8.7` | `vendor/bin/pest` + `vendor/bin/phpstan analyse` на PHP 8.6 + PG 19 (`ext-sodium`) |
| `vaulter-ai` | `composer.json`, `packages/*/composer.json`: `php >=8.4 <8.7`; guard `packman.schema.auto_load_migrations === true` в `OfficeServiceProvider` и `DocumentsAiServiceProvider` | `vendor/bin/pest` + проверка `Migrator::paths()` при `auto_load_migrations=false` + PHPStan |
| `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets` | `composer.json`, `packages/*/composer.json`: `php >=8.4 <8.7` | `composer update` + `vendor/bin/pest` + PHPStan на PHP 8.6 |
| `tariffler` + `tariffler-E3.1` *(два worktree одного git-репо, `A3 #8`!)* | Создать **ДВЕ раздельные ветки**: `chore/php86-pg19-compat-e2` (в `tariffler` от `work/E2.1` `c3e708361aa1d06379781479d4985f1f4de5bccc`) и `chore/php86-pg19-compat-e3` (в `tariffler-E3.1` от живого `HEAD` **`work/E4.2` `fe81c18720a7f2e4c3b6c3749b2927007911cae3`** — предками уже являются `work/E3.3` `01d1d819` и `work/E3.4` `bddbbc8`, `SeatOccupancy.php` уже присутствует!); зафиксировать результирующие 40-hex SHA как **`TARIFFLER_E2_COMPAT_SHA`** (`!= c3e70836...`) и **`TARIFFLER_E3_COMPAT_SHA`** (`!= fe81c187...`); в обеих ветках поднять `php >=8.4 <8.7`, убрать platform-эмуляцию `8.4.0`, перевести `scripts/with-postgres.sh` на `postgres:19-alpine` (mount `/var/lib/postgresql`), guard `auto_load_migrations === true` в провайдерах; объединение обеих compat-веток в `main` — в `P4.1` с гейтом по обоим compat SHA! | `scripts/with-postgres.sh` + `vendor/bin/pest` + `vendor/bin/phpstan` (проверить `SELECT current_setting('server_version_num')` >= `190000`, `SHOW data_directory` ~ `^/var/lib/postgresql/19/` и чистую установку на PHP 8.6 без `--ignore-platform-reqs`!) |
| `chatom` | `composer.json`, `packages/*/composer.json`, `integrations/*/composer.json`: `php >=8.4 <8.7`; проверить `packman-plugins ^0.1.2` | `vendor/bin/pest` + PHPStan на PHP 8.6 + PG 19 |
| `sockit` | `packages/testkit/composer.json` (и root/субпакеты): `php >=8.4 <8.7` | `vendor/bin/pest` + PHPStan на PHP 8.6 + PG 19 |
| `commerz` | `composer.json`, `packages/*/composer.json`: расширить `brick/math` до `^0.14.2 || ^0.15 || ^0.16 || ^0.17 || ^1.0`; проверить совместимость `RoundingMode` и арифметики | 1) тесты с текущей веткой `brick/math ^0.17`; 2) отдельная установка с принудительным `brick/math:1.0.*` + полный `composer test` + PHPStan max на PHP 8.6 + PG 19 |

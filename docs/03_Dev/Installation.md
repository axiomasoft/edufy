---
parent: "[[Edufy]]"
type: runbook
tags: [edufy, installation]
created: 2026-09-24
updated: 2026-09-24
---

# Чистая установка Edufy — проверенный локальный путь

Установочный путь P2.2 выполняется на отдельной среде P2.1. Нужны запущенные
`app` и `pgsql`; команды выполняются из корня репозитория. Код выхода 0
означает успех, ненулевой останавливает следующий шаг.

```bash
make test-env-create TEST_RUN_ID=p2_install_a
TEST_RUN_ID=p2_install_a make test-preflight
TEST_RUN_ID=p2_install_a make test-artisan ARGS="migrate --force"
TEST_RUN_ID=p2_install_a make test-artisan ARGS="db:seed --force"
TEST_RUN_ID=p2_install_a make test ARGS="tests/Feature/Installation/CleanInstallTest.php"
```

`db:seed` устанавливает настройки, scope levels, AI definitions и опорную
пару `RU`/`RU-MOW` через стабильные коды. Повтор не меняет существующие
`is_active`, идентификаторы и пользовательские настройки. Он не создаёт
администратора или школу.

Подготовить credential **внутри app-контейнера**; секрет не передаётся как
аргумент процесса и не попадает в лог. Пример для интерактивного терминала:

```bash
read -rsp 'Initial admin credential: ' EDUFY_BOOTSTRAP_CREDENTIAL
printf '\n'
printf '%s\n' "$EDUFY_BOOTSTRAP_CREDENTIAL" | docker compose --env-file .env --env-file .env.docker exec -T -e TEST_RUN_ID=p2_install_a app sh -c 'umask 077; cat > "/var/www/html/storage/framework/testing/runs/$TEST_RUN_ID/initial.secret"'
unset EDUFY_BOOTSTRAP_CREDENTIAL
TEST_RUN_ID=p2_install_a make test-artisan ARGS="edufy:bootstrap --admin-email=owner@example.test --country=RU --region=RU-MOW --school-key=school-a --credential-file=/var/www/html/storage/framework/testing/runs/p2_install_a/initial.secret"
```

Заменить email, school key и credential на установочные значения. Файл
должен принадлежать пользователю процесса и иметь права `0600`; команда
проверяет это до записи. Первый admin создаётся только явным
`edufy:bootstrap`. SchoolOrg создаёт школу по ключу с явной парой
страна/регион и правом `admin.school.create`; Identity проверяет реального
администратора и AzGuard grant; Government подтверждает активную пару.
Операция admin + school + audit атомарна. Повтор с тем же ключом возвращает
ту же школу, не меняет credential, настройки и audit count. Чиновник и
чужой country context получают отказ без школы. Тестовые fault points
`--fail-after=admin|school` доступны только при `APP_ENV=testing` и
откатывают всю операцию; повтор безопасен.

Проверка и удаление только выделенных ресурсов:

```bash
make test-env-destroy TEST_RUN_ID=p2_install_a
```

`CleanInstallTest` проверяет повтор seed, оба fault point, сохранность
credential/settings, один admin/school/audit и отрицательные actor/context
кейсы. Код выхода `make test` и `make test-env-destroy` — 0 на проверенном
локальном запуске 2026-09-24. Production rollout и upgrade относятся к P7.

## Каталоги сервисов — PLAN2.P4.6

После миграций и установки scope levels существующим `SetScopeLevelsSeeder`
release job вызывает:

```bash
tools/bin/release-catalogs platform "$PLATFORM_IMAGE"
```

`PLATFORM_IMAGE` — immutable image ID `sha256:…` или registry reference с `@sha256:…`. Job передаёт существующую сеть через
`EDUFY_RELEASE_NETWORK` и `APP_KEY`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`,
`DB_PASSWORD` из своего окружения; при необходимости также `DB_PORT`, `DB_SCHEMA`,
`DB_CONNECTION` и настройки cache/Redis. Локальные `.env` не читаются.

Runner проверяет owner label образа, затем запускает в нём
`php artisan platform:catalog:sync --no-interaction` без source mounts и возвращает
его настоящий exit. Миграции и выпуск выполняет вызывающий release job; ошибка
останавливает дальнейшие шаги. Повторная синхронизация неизменённого settings
каталога не меняет строки; исчезнувшие definitions становятся inactive, значения
и overrides сохраняются. Platform settings и его локальные lifecycle declarations
читаются из `contracts/*/platform/v1/*.json`, включённых в образ.

P4.7 добавляет `contracts/*/notifications/v1/categories.json` в образ Notifications:
только данные категорий, без кода чужих модулей. После миграций Notifications
release job явно вызывает `tools/bin/release-catalogs notifications "$NOTIFICATIONS_IMAGE"`
с той же immutable image и сетью/DB credentials Notifications. Команда синхронизирует
все категории атомарно; повтор без изменений не пишет строки, отсутствующие обычные
категории становятся inactive. Смена владельца и ослабление crisis floor запрещены.
Ошибка sync прерывает release job; boot, queue и scheduler сами sync не запускают.

После миграций и **до запуска/обновления HTTP и workers** release job обязан
успешно завершить Notifications catalog sync из того же immutable image. Guard
рабочих HTTP и event paths требует активную локальную проекцию; boot, admission и
доставка не регистрируют категории. Старые category_registry/module_catalog
операции и PHP-регистраторы удалены. Ошибка sync останавливает release до переключения
на новый код. Возврат к прежнему образу не требует удаления проекции: её owner,
значения и crisis floor сохранены 1:1.

`crisis` принадлежит `ai/AiCore`; AI явно разрешает HTTP producer `school` через
`additional_intent_producers: ["school"]` только у этой категории. Bearer и submit
permission обязательны. Рабочие handlers сохраняют новый запрос, доставку и replay;
посторонние producers отклоняются. Event guard проверяет trusted registry metadata,
включая единственного `emitters` у локальных consumer envelope-классов. HTTP grant
не выдаёт School право эмиссии AI crisis-события.

Адресные проверки JSON loader и команды не доказывают production rollout.
Изолированный image smoke и полная release-приёмка остаются pending до P7.3.

## Application image — P2.4 → P7

Образ содержит исходники, production vendor и Vite assets; app/queue/scheduler
используют один `EDUFY_IMAGE`. В `compose.prod.yaml` единственный application
mount — выделенный `app_storage`. Код, vendor и build не монтируются, frontend
не собирается при старте. Пользователь — `www-data`; автоматические миграции
при старте отключены. Compose использует отдельный проект `edufy-local`;
`-p` позволяет задать собственный. PostgreSQL/Redis не публикуют порты.

Нужны Docker/BuildKit, Python 3.12+, Git и local object databases AzGuard/Chatom.
`AZGUARD_PATH` и `CHATOM_PATH` могут указывать на любые клоны с нужными commits;
по умолчанию — `../packages/azguard` и `../packages/chatom`. Незакоммиченные
файлы пакетов не читаются.

```bash
# Commit должен содержать Dockerfile и application-sources.json.
make image APP_REVISION=<full-40-character-commit>

# Dirty worktree: отдельный локальный build commit без изменения HEAD/index.
python3 docker/build-application.py --snapshot

# Повторная сборка snapshot по напечатанной revision:
python3 docker/build-application.py --revision <full-40-character-commit>

# Полная локальная проверка со сборкой текущего snapshot:
bash docker/tests/application-image-contract.sh

# Проверка уже собранного образа:
EDUFY_CONTRACT_IMAGE=edufy/app:<revision> bash docker/tests/application-image-contract.sh
```

Snapshot сохраняется под `refs/edufy/image-snapshots/<revision>` и включает
объявленные build inputs. `.env`, runtime storage, host vendor и uploads
не передаются. Production-слои исключают module tests и CONTEXT.md.
Реестр `docs/03_Dev/design/19_MODULE_MAP.md` включён намеренно: его читает
`ModuleRegistryReader` при boot. PHP и Node base images закреплены digest.
`composer install --no-dev` и `npm ci` используют существующие lockfiles.
[Build contexts](https://docs.docker.com/build/concepts/context/) передают
экспортированные private archives только в dependency stage.

`docker/application-sources.json` связывает private path dependency с commit,
SHA-256 `git archive` и reference из `composer.lock`. Path reference не считается
Git-коммитом: отдельно проверяются архив и package metadata. Отсутствующий commit,
иной hash или несоответствие lock приводят к отказу; подмена на HEAD/live checkout
не предусмотрена. Vaulter не установлен. Labels `org.opencontainers.image.revision`
и `net.edufy.dependency-provenance` фиксируют app commit и хеш manifest + обоих
lockfiles. Manifest есть внутри `/usr/share/edufy/application-sources.json`.

Контракт создаёт уникальный `edufy_image_*` Compose project с dummy credentials,
internal network и БД `*_test`; проверяет фактическую БД до миграций и удаляет
только собственные containers/volumes. Проверяются `/up`, vendor/assets, non-root,
общая storage, image ID/revision всех ролей, worker commands, неизменность served
source после правки хоста и negative fixtures `latest`, source mount, недоступный
private source. `--validate-config <json>` вызывает тот же rejecting validator.

**Chatom frozen:** `dc3fc722512e91771f2f7c81699e4089eb16f29a`. По указанию владельца
обновление и миграция на новое API выполняются отдельно после разработки пакета.
Новый commit `df2aab38eb0385cc81277149eacd89814bf36bc8` проверен и пока отвергнут:
`package:discover` запрещает общий storage у `school_messenger` и `default`
без `aliasOf()`/отдельных таблиц/connection. В P2.4 настройки панелей не менялись.

P7 получает image ID/revision из `findings/P2-application-image.md` активного плана.
Image ID (`sha256:…`) — локальный content digest, не registry RepoDigest.
Registry push, production deployment, upgrade/rollback/restore, worker draining
и release gates не проверены. Побитовая идентичность rebuild не заявлена:
установка OS build dependencies и Vite fonts требуют сети.

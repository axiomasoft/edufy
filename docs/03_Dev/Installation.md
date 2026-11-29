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
локальном запуске 2026-09-24.

## Производственные образы и допуск релиза

В [compose.prod.yaml](../../compose.prod.yaml) объявлены 14 HTTP-ролей,
12 workers и 11 schedulers. У каждого сервиса свой образ, `APP_KEY` и том
`<service>_storage`. Каждый worker обрабатывает очереди своего сервиса из
`apps/<service>/service.json`. У `public` объявлен worker. PostgreSQL (`pgsql`) и Redis используют закреплённые digest и
постоянные тома `pgsql_data` и `redis_data`. Подключите TLS-прокси к сети
Compose и направьте трафик на `<service>-http:8080`. Для production wire-вызовов
настройте HTTPS URL и учётные данные каждой пары caller/owner по требованиям
`OwnerEndpoint`.

Рендерер читает манифесты в порядке ID. После изменения ролей или очередей
обновите сгенерированный Compose и проверьте результат.

```bash
php8.5 tools/bin/compose-prod --write
php8.5 tools/bin/compose-prod --check
```

Соберите по образу на каждый сервис из чистой ревизии. Сборка использует
[сервисный Dockerfile](../../docker/app.Dockerfile) и lockfile этого сервиса.
Подготовьте закреплённые private-зависимости через
[tools/bin/fetch-private](../../tools/bin/fetch-private). Пример сборки и
инвентаризации School использует `RELEASE_REVISION` с полным Git SHA.

```bash
php tools/bin/image build school --tag="edufy/school:$RELEASE_REVISION"
php tools/bin/image inventory school --tag="edufy/school:$RELEASE_REVISION"
```

Сформируйте JSON-объект из 14 пар `service → image` и укажите путь к
нему в `RELEASE_MANIFEST`. Значение — полный
registry reference `repository@sha256:…` или локальный image ID `sha256:…`.
Загрузите образы в Docker Engine релиза. Выполняйте допуск из checkout
ревизии образов, чтобы SHA-256 и Composer content hash совпадали с её
lockfiles. `--expected-base-digest` сверяет полное значение label, включая
upstream digest для локальной базы. `--allow-partial` предназначен для
адресных проверок. Для production Compose нужен receipt на все 14 сервисов.

```bash
export RELEASE_BUNDLE="storage/hybrid/release/$RELEASE_REVISION"
mkdir -p "$(dirname "$RELEASE_BUNDLE")"
php tools/bin/release-admit --manifest="$RELEASE_MANIFEST" \
  --expected-revision="$RELEASE_REVISION" \
  --out-bundle="$RELEASE_BUNDLE"
```

Допуск проверяет service/revision/base labels, оба хеша `composer.lock`
и свежий inventory с успешным `package:discover`. После проверки всех образов
команда атомарно публикует каталог с `admitted.env` и `receipt.json` и
отклоняет уже существующий путь. Receipt содержит SHA-256 точных байтов
env-файла. Заголовок env-файла содержит идентификатор набора и SHA-256
содержимого receipt без поля `env_sha256`.

## Развёртывание

Передайте из хранилища секретов `DB_DATABASE`, `DB_USERNAME` и `DB_PASSWORD`
для PostgreSQL bootstrap, отдельный `EDUFY_<ID>_APP_KEY` для каждого сервиса
и `EDUFY_<ID>_DB_PASSWORD` для каждого владельца схемы. Compose закрепляет
логин `<schema>_runtime` за каждой ролью владельца, включая
`public_portal_runtime` для `public`. Admin и Student работают без SQL
credentials. Admin использует Redis для кеша и сессий.
Student использует Redis для кеша и хранит файлы сессий в tmpfs под
`storage/framework/sessions`. Перезапуск Student очищает этот tmpfs.

Передайте URL и credentials исходящих Wire-клиентов согласно их ключам
в `compose.prod.yaml`. Для развёртывания экспортируйте `RELEASE_BUNDLE`
с путём к каталогу релиза. По умолчанию Make использует каталог
`storage/hybrid/release`.

```bash
make prod-config
make prod-release-order
```

`make prod-config` проверяет актуальность Compose и сверяет образы и логины
ролей. Для прямой проверки используйте
`php tools/bin/release-admit --verify-compose --bundle="$RELEASE_BUNDLE"`.
При развёртывании Make проверяет временную копию набора в закрытом каталоге.
Все команды Compose в рамках этого запуска используют тот же проверенный env-файл.
Конфликтующая `EDUFY_<ID>_IMAGE` в shell останавливает развёртывание.

Для пары, опубликованной через `--out-env` и `--out-receipt`, передайте
`ADMITTED_ENV` в Make или `--env-file` в CLI. По умолчанию проверка
ищет соседний файл с суффиксом `.receipt.json`. Для другого имени
передайте `ADMITTED_RECEIPT` в Make или `--receipt` в CLI.

Запускайте DB-команды из checkout релиза с production vendor и PHP 8.5
(`php` в `PATH`) с `pdo_pgsql`. Release runner должен иметь доступ к
PostgreSQL. Передайте `EDUFY_DB_HOST`, `EDUFY_DB_PORT` (по умолчанию 5432),
`EDUFY_DB_DATABASE` и отдельные `EDUFY_DB_PASSWORD_<ROLE>`.
`EDUFY_DB_DATABASE` должна совпадать с `DB_DATABASE` в Compose.
Для первого provision также нужны `EDUFY_DB_ADMIN_USER`,
`EDUFY_DB_ADMIN_PASSWORD` и пароли всех плановых ролей.

1. Запустите `make prod-infra` и дождитесь готовности `pgsql` и `redis`.
   На новой базе выполните `php tools/bin/db provision` для создания схем
   и ролей.
2. Выполните `php tools/bin/db migrate all`. Команда применяет миграции с
   отдельным migrator каждой owner-схемы и выдаёт runtime-права.
3. Выполните `Platform\Database\Seeders\SetScopeLevelsSeeder`. Затем
   вызовите `tools/bin/release-catalogs platform "$PLATFORM_IMAGE"` и
   `tools/bin/release-catalogs notifications "$NOTIFICATIONS_IMAGE"` с
   допущенными digest. Runner использует `EDUFY_RELEASE_NETWORK` и настройки
   приложения соответствующего владельца, включая ключ и runtime DB credentials.
   Platform валидирует lifecycle declarations и обновляет проекцию settings.
   Notifications обновляет проекцию категорий с сохранением owner и crisis
   floor. Повторная синхронизация сохраняет пользовательские значения и overrides.
4. Выполните `php tools/bin/db maintenance ai ai:ensure-partitions` под ролью
   `ai_maintenance`. Настройте регулярный запуск этой же команды в отдельной
   maintenance job с `EDUFY_DB_PASSWORD_AI_MAINTENANCE`.
5. Запустите приложения или переключите их на новые образы через `make prod-up`.
   Compose ждёт HTTP `/up` и heartbeat у workers и schedulers.

После первоначального provision `make prod-db-migrate` выполняет шаги 1–4.
`make prod-deploy-code` также переключает контейнеры после подготовки базы.
Ошибка подготовки останавливает release job до запуска новой версии.

Используйте `make prod-artisan SERVICE=school ARGS="about"` для одноразового
контейнера из образа `school-http`. Прямая команда для любой из 14 console-ролей
выглядит так.

```bash
docker compose --env-file "$RELEASE_BUNDLE/admitted.env" -f compose.prod.yaml \
  run --rm school-http php artisan about
```

`prod-up`, `prod-down`, `prod-ps`, `prod-logs` и `prod-restart` принимают
опциональный `SERVICE=school-http`. `make prod-doctor` проверяет все
роли Compose или роль, указанную через `SERVICE`, например `school-worker`.
Команда требует запущенный контейнер, статус `healthy` при настроенном
healthcheck и доступность `/up` у HTTP-ролей.

`community-realtime` объявлен в профиле `realtime` и исключён из штатного
запуска и допуска runnable-ролей. До интеграции `laravel/reverb` в
`apps/community` явный запуск выводит причину блокировки и завершается с
кодом 78 без перезапуска.

## Откат образов

Подготовьте checkout прежней ревизии, JSON-манифест и указанные в нём
образы. Укажите проверенный `RELEASE_BUNDLE` прежней ревизии. Если набора ещё
нет, создайте его через `tools/bin/release-admit` с полным Git SHA прежней
ревизии. Выполните `make prod-config`, затем `make prod-up` для переключения.
Перед переключением проверьте совместимость установленных схем и каталогов
с выбранной ревизией. Переключение образов сохраняет тома и проекции.
Откат схемы выполняется отдельной процедурой.

# Локальные инструменты Edufy

Выполняйте команды из корня checkout. Приложения, lint PHP 8.5 и QA работают в образе `edufy/tools:local`; host PHP >=8.4 выполняет repository orchestration. В корне нет `composer.json`: устанавливайте зависимости отдельно для `tools/`, приложений и пакетов.

## Проверка окружения

Нужны Docker daemon с Compose, Bash, Git, host PHP, rsync, GNU coreutils (`timeout`, `realpath`, `cp --reflink`) и util-linux (`flock`, `setsid`). Node/pnpm нужны для frontend; `gh` необязателен для локального PHP harness. Передайте credentials через локальное окружение; команды ниже не выводят их значения.

Tools Compose использует отдельные настройки и отключает автоматическое чтение `.env`. UID/GID обеспечивают запись контейнера от имени владельца checkout.

```bash
export COMPOSE_DISABLE_ENV_FILE=1
export EDUFY_TOOLS_UID="$(id -u)"
export EDUFY_TOOLS_GID="$(id -g)"
docker version
docker compose version
docker compose -f docker/compose.tools.yaml --profile db config --quiet
php tools/bin/fetch-private --check
docker image inspect edufy/tools:local --format '{{.Id}}'
```

В rootless Docker UID контейнера может отображаться в другой host UID. Если запись с `1000:1000` в owned snapshot не проходит, проверьте `0:0` через `EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 bash helper/tools/docker-smoke.sh`. Используйте подтверждённую writable пару для последующих команд. В локальном preflight 2026-10-27 `0:0` внутри rootless-контейнера соответствовал владельцу checkout `1000:1000` на host; установка host UID внутри такого контейнера давала `Permission denied`.

Если private checkout отсутствуют, выполните `php tools/bin/fetch-private`: команда получает exact pins из manifest. `--bump` меняет pins и относится к обновлению зависимостей. Если образ отсутствует или изменился Dockerfile, соберите его отдельно; затем установите QA tooling и проверьте PHP контейнера.

```bash
docker compose -f docker/compose.tools.yaml build tools
docker compose -f docker/compose.tools.yaml run --rm -T --no-deps --entrypoint composer tools -d tools install --prefer-dist --no-interaction --no-progress
docker compose -f docker/compose.tools.yaml run --rm -T --no-deps --entrypoint php tools --version
docker compose -f docker/compose.tools.yaml down --remove-orphans
```

Host PHP 8.4 не подходит для lint исходников приложения, которое требует PHP 8.5. Старые записи в `helper/STRATEGY.md` про облачный box, `/workspace`, запуск `dockerd`, `iptables-legacy`, storage driver и mirror scripts описывают историческое окружение. Локальный bootstrap не меняет daemon, firewall или настройки dev БД.

## Быстрая проверка harness

Сначала проверьте shell fixtures: они создают временный Git-репозиторий и подменяют Docker, Composer и suite. Они проверяют propagation ошибок, таймаут, прерывание, snapshot, vendor и lock; они не доказывают поведение приложения.

```bash
bash helper/tools/harness-selftest.sh
```

Первый smoke проверяет версию PHP и запись из единственного tools-контейнера в owned snapshot. Следующая команда проверяет workspace rules; она подходит для согласованного candidate. Обе команды обходятся без app vendor и PostgreSQL. `CI_ONLY` выбирает конкретные `job/step`; неизвестный scope, некорректная regex и пустой выбор возвращают exit 2.

```bash
bash helper/tools/docker-smoke.sh
CI_LIGHT=1 CI_ONLY='^workspace/check$' helper/tools/ci-local.sh static
```

Helpers печатают SHA candidate snapshot, путь worktree и каталог логов. `selected.txt` содержит точный выбор; `summary.txt` содержит результаты. Ошибка выбранного шага, отсутствие результата, таймаут или ошибка cleanup возвращают ненулевой exit. `EDUFY_STEP_TIMEOUT` задаёт лимит одного шага в секундах; по умолчанию он равен 1800.

## Scoped тесты

Используйте `tools/bin/suite` для disposable ресурсов и `tools/bin/test` как runner внутри tools environment. Сначала выбирайте затронутый модуль, contour и непустой фильтр; полный сервис запускайте, когда нужен весь его набор. PostgreSQL tools-проекта не публикует порты; runner изолирует тестовые БД и storage по `TEST_RUN_ID`.

`tools/bin/test module …` и `service …` перед запуском проверяют локальные Composer path packages только выбранного приложения; fixture owners проверяются перед их фактическим запуском. Preflight сравнивает содержимое файлов, поэтому обнаруживает stale копии даже при одинаковых размере и mtime. Он копирует только изменения в `apps/<service>/vendor`, удаляет устаревшие файлы и при изменении состава файлов выполняет offline `composer dump-autoload` без plugins/scripts. Повторный запуск с актуальной копией ничего не копирует и не запускает Composer. Корректные Composer symlinks на исходники этого checkout уже актуальны.

Preflight не выполняет `composer install`, не обращается к сети и не исправляет ownership через `chown`. Отсутствующие зависимости, изменённые lock/package metadata, чужие symlinks/hardlinks и недоступный для записи vendor останавливают запуск с диагностикой. Настройте зависимости отдельно; для rootless Docker сохраните проверенную пару `EDUFY_TOOLS_UID`/`EDUFY_TOOLS_GID` (включая `0:0`). Host-команда `tools/bin/test <service>` сохраняет эти значения и также требует заранее установленный Pint. Неудачный offline autoload rebuild оставляет marker в vendor: следующий запуск повторит rebuild до выполнения тестов. Быстрая проверка preflight без Docker и БД: `php tools/tests/test-vendor.php`.

```bash
tools/bin/suite identity Identity application --filter=PrincipalResolveWireTest
tools/bin/suite identity
helper/tools/par-suites.sh review identity:Identity:application:PrincipalResolveWireTest
helper/tools/par-suites.sh --stop review
```

`par-suites` по умолчанию использует одну дорожку: disposable БД разделены, но роли PostgreSQL принадлежат общему cluster. `EDUFY_PAR_LANES` позволяет параллельно выполнять разные сервисы только после доказательства изоляции общих ролей/vendor; внешний heavy lock координирует другие runs, но не устраняет конфликты внутри одного run. Exit 3 означает `no-tests`: это отдельный результат, который не подтверждает поведение. Precommit выполняет в таком случае class-load smoke, явно отмечает отсутствие behavioral proof и завершается с ошибкой при падении smoke.

Полный `tools/bin/gate` и `ci-local.sh all` выполняйте на согласованной контрольной точке. Каталог `ci-local` отражает перечисленные в скрипте проверки; добавление job в CI требует явного обновления этого каталога. Лёгкий smoke и shell fixtures не заменяют приёмку P4–P7.

## Snapshot, lock и cleanup

Snapshot включает HEAD, staged/unstaged изменения, удаления и все новые nonignored файлы. Helpers используют временный index и сохраняют реальный index пользователя. Vendors копируются с независимыми inode (`cp --reflink=auto`), поэтому Composer, autoload и marker в snapshot не записывают в vendor исходного checkout.

По умолчанию snapshots находятся в `$(git rev-parse --git-common-dir)/edufy-snapshots/`. `EDUFY_SNAPSHOT_ROOT` задаёт другой каталог вне рабочего дерева. Каждый run получает отдельный `mktemp` каталог и ownership record; новый run с тем же prefix не уничтожает старый. `--stop` сверяет PID, время старта и process group; stale record не даёт права сигналить другой процесс.

Тяжёлые canonical tools и helpers используют `tools/bin/lib/heavy-run.sh`. Lock по умолчанию находится в общем Git-каталоге и сериализует связанные worktrees. Для координации независимых clones задайте всем процессам одинаковый абсолютный `EDUFY_HEAVY_LOCK`. Дочерний процесс наследует FD200; значение `EDUFY_HEAVY_LOCK_OWNER` само по себе не разрешает обход блокировки.

Логи живут в настоящем каталоге внутри snapshot и видны контейнеру через `/app`. Основной checkout показывает текущий каталог логов через временную symlink; на выходе helper переносит каталог назад, сохраняет остальные receipts и удаляет только owned snapshot. Ошибка сохранения evidence оставляет snapshot на диске и возвращает failure. HUP, INT и TERM запускают тот же cleanup; принудительное SIGKILL требует последующего разбора ownership record и оставшихся ресурсов.

Precommit проверяет текущий working-tree candidate против HEAD. Он запускает `workspace manifest --check`; генерацию выполняйте отдельно командой `php tools/bin/workspace manifest --write`, когда изменения требуют обновления generated files. Смешанный staged/unstaged index не является отдельной проверенной версией: перед commit приведите candidate к тому состоянию, которое намерены сохранить.

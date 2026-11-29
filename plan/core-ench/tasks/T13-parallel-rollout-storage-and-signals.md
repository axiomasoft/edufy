---
id: T13
slug: parallel-rollout-storage-and-signals
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S10]
audits: [OPS]
evidence: plan/core-ench/evidence/T13.json
log_dir: storage/hybrid/modernization/T13
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T13: Разделить `SIGQUIT` (HTTP) / `SIGTERM` (worker/scheduler), `nocopy` storage initializer и параллельный rollout

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` жизненный цикл продакшн-контейнеров имеет четыре операционных дефекта:

1. **Гонка Docker volume copy-up и костыль `COMPOSE_PARALLEL_LIMIT=1`:** в `tools/bin/compose-prod:200-202` все 14 томов `<id>_storage` монтируются коротким синтаксисом (`<id>_storage:/var/www/html/storage`), из-за чего одновременный старт `*-http`, `*-worker` и `*-scheduler` конкурирует за copy-up пустого volume. В качестве обхода в `docker/Makefile:199` задано `COMPOSE_PARALLEL_LIMIT=1`, что принудительно сериализует выкладку 37 контейнеров.
2. **Скрытие `build-report` под томом `storage`:** в `docker/app.Dockerfile:42` артефакты сборки копируются в `/var/www/html/storage/edufy-build/`, а `tools/bin/image` читает `/var/www/html/storage/edufy-build/package-discover.status` в **двух** местах (`L236` и `L260`). При переходе на `volume.nocopy: true` пустой volume смонтируется поверх `/var/www/html/storage` и скроет `edufy-build/`. Кроме того, staging контекста сборки в `tools/bin/image:94-149` не включает `docker/php/` и `docker/nginx/`.
3. **Неправильный `stop_signal` для HTTP-контейнеров:** в `tools/bin/compose-prod:43-104, 261-299` все роли наследуют `SIGTERM`, тогда как 14 HTTP-контейнеров (`serversideup/php:8.5-fpm-nginx` + S6 Overlay) для graceful drain активных HTTP/FastCGI запросов требуют `SIGQUIT`, а 12 `*-worker` и 11 `*-scheduler` (Laravel CLI `queue:work` / `schedule:work`) требуют `SIGTERM`.
4. **Отсутствие идемпотентного инициализатора storage-томов:** нет безопасного автономного инициализатора с `flock` и version marker, запускаемого из того же admitted digest с `--network=none`, без секретов и без рекурсивного `chown -R` по пользовательским данным.

**Цель задачи:** перевести 14 `<id>_storage` томов на длинный синтаксис с `volume.nocopy: true`, перенести `edufy-build/` в `/var/www/html/var/edufy-build/` и добавить staging `docker/php` + `docker/nginx` в `tools/bin/image`, создать `docker/php/init-storage.php`, интегрировать инициализацию томов и `COMPOSE_PARALLEL_LIMIT ?= 4` в `docker/Makefile`, разделить `stop_signal` (`SIGQUIT` для 14 `*-http`, `SIGTERM` для 12 `*-worker` и 11 `*-scheduler`), обновить `tools/tests/compose-prod-hardening.sh`, `docs/operations/releases/deployment.md` и создать `tools/tests/production-storage-init.sh`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D09` (`nocopy` storage initializer, `SIGQUIT`/`SIGTERM`, параллельный rollout).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S10-production-lifecycle.md`: Часть I (§1.1–§1.5) и чеклист ревьюера (`T13`).
- Из `read_scope` и `modify`:
  - `compose.prod.yaml` (только чтение — регенерируется в барьере `T17`!)
  - `compose.prod.files.yaml` (только чтение — регенерируется в барьере `T17`!)
  - `tools/bin/compose-prod` (`L35-299`)
  - `docker/Makefile` (`L180-328`)
  - `docker/app.Dockerfile` (`L1-64`)
  - `tools/bin/image` (`L90-275`)
  - `tools/tests/compose-prod-hardening.sh` (`L1-160`)
  - `docs/operations/releases/deployment.md`

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T13`):

### Разрешено изменять (`modify`)
- `tools/bin/compose-prod`
- `docker/Makefile`
- `docker/app.Dockerfile`
- `tools/bin/image`
- `tools/tests/compose-prod-hardening.sh`
- `docs/operations/releases/deployment.md`

### Разрешено создавать (`create`)
- `docker/php/init-storage.php`
- `tools/tests/production-storage-init.sh`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T13.json`

### Область чтения (`read_scope`)
- `compose.prod.yaml`
- `compose.prod.files.yaml`

### Не трогать / Out-of-Scope
- `compose.prod.yaml` и `compose.prod.files.yaml` — это файлы из `plan/core-ench/inventory/generated-files.json`! В `T13` **категорически запрещено** запускать `php tools/bin/compose-prod --write` или `--write --files` поверх корневых файлов репозитория! Все тесты в `T13` проверяют генератор, записывая вывод во временные файлы (например в `storage/hybrid/modernization/T13/`), а канонические `compose.prod.yaml` и `compose.prod.files.yaml` перегенерируются в барьере `T17`.
- Секреты `compose.prod.files.yaml` (dir-mount), `FileSecrets.php` и `prod-doctor` inode check (это задача `T21`).
- Бюджеты памяти / `PHP_FPM_PM_MAX_CHILDREN` для BFF / `docker/php/php.ini` / `warm-opcache.php` (это задача `T34`).
- `docker/nginx/default.conf` и `X-Accel-Redirect` (это задачи `T23` и `T43`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `docker/php/init-storage.php`
Точно реализовать скрипт из `S10` §1.4:
1. Shebang `#!/usr/bin/env php`, `declare(strict_types=1);`, права `0755`.
2. Аргументы: `$root = $argv[1] ?? '/var/www/html/storage'`, `$uid = isset($argv[2]) ? (int) $argv[2] : 33`, `$gid = isset($argv[3]) ? (int) $argv[3] : 33`.
3. Эксклюзивный `flock($lockFp, LOCK_EX)` на `<root>/.edufy-storage-init.lock`.
4. Версионный маркер `<root>/.edufy-storage-schema-version` (`"v1\n"`), записываемый атомарно через временный файл `<marker>.tmp.<pid>` + `rename()`.
5. Создание строго 10 скелетных директорий: `app`, `app/private`, `app/public`, `framework`, `framework/cache`, `framework/cache/data`, `framework/sessions`, `framework/testing`, `framework/views`, `logs`.
6. Отказ (exit 1) при обнаружении symlink на месте любого скелетного каталога (`is_link($dir)`).
7. При запуске от `root` (`posix_geteuid() === 0`): точечный `chown`/`chgrp`/`chmod 0775` **только на сами скелетные каталоги**, корень и lock-файл — **НИКОГДА не делать рекурсивный `chown -R`** по содержимому `app/private`, `app/public` или `logs`!
8. Вывод `init-storage: ok (<root>, v1)` и `exit 0`.

### Шаг 2. Обновить `docker/app.Dockerfile` и `tools/bin/image`
1. В `docker/app.Dockerfile`:
   - На `L42` перенести копирование отчёта сборки из `/var/www/html/storage/edufy-build/` в `/var/www/html/var/edufy-build/`:
     `COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/var/edufy-build/`
   - В стадии `runtime` скопировать инициализатор storage с правами `0755`:
     `COPY --chmod=755 docker/php/init-storage.php /usr/local/lib/edufy/init-storage.php`
2. В `tools/bin/image`:
   - В staging build-контекста `$ctx` (`L94-149`) добавить копирование `docker/php` и `docker/nginx` (через `rsync -a --exclude=Dockerfile`), чтобы `docker/php/init-storage.php` и будущие конфиги `T23`/`T34`/`T43` попадали в build-контекст.
   - Обновить **ОБА** пути чтения `package-discover.status` (`L236` и `L260`) с `/var/www/html/storage/edufy-build/package-discover.status` на `/var/www/html/var/edufy-build/package-discover.status`.

### Шаг 3. Обновить `tools/bin/compose-prod`
1. В `renderProductionCell()` (`L200-202`) заменить короткий синтаксис монтирования `<id>_storage` на длинный синтаксис Compose Specification с `volume.nocopy: true`:
   ```yaml
     volumes:
       - type: volume
         source: <id>_storage
         target: /var/www/html/storage
         volume:
           nocopy: true
   ```
   (Тома `pgsql_data` и `redis_data` оставить без `nocopy`.)
2. Разделение `stop_signal`:
   - В `x-application` сохранить `stop_signal: SIGTERM` (для 12 `*-worker` и 11 `*-scheduler`).
   - В `x-http` (`L82-104`) добавить `stop_signal: SIGQUIT`, а в `renderProductionRole()` (`L264`) для роли `http` гарантировать детерминированный `stop_signal: SIGQUIT` (чтобы `docker compose config --format json` во всех версиях Compose выдавал `"stop_signal": "SIGQUIT"` для всех 14 `*-http` и `"stop_signal": "SIGTERM"` для всех 12 `*-worker` и 11 `*-scheduler`).

### Шаг 4. Обновить `docker/Makefile` и `docs/operations/releases/deployment.md`
1. В `docker/Makefile`:
   - Заменить `COMPOSE_PARALLEL_LIMIT=1` (`L199`) на `COMPOSE_PARALLEL_LIMIT ?= 4` и `production_up = COMPOSE_PARALLEL_LIMIT=$(COMPOSE_PARALLEL_LIMIT) ... up -d --wait`.
   - Добавить шаг `init_production_storage` перед `$(production_up)` в `prod-up` (`L201-210`) и `prod-deploy-code` (`L268-271`):
     - из `compose config --format json` извлекаются реальные имена томов `<project>_<id>_storage` и admitted digest образов сервисов (для всех 14 сервисов или выбранного `$(SERVICE)`);
     - для каждого тома запускается `docker run --rm --network=none --user 0:0 --entrypoint php -v <volume_name>:/var/www/html/storage <admitted_image> /usr/local/lib/edufy/init-storage.php` — ноль сети, ноль секретов, тот же admitted digest.
2. В `docs/operations/releases/deployment.md`: задокументировать `volume.nocopy: true`, обязательный шаг `init-storage.php` из admitted digest (`--network=none`, без секретов), `COMPOSE_PARALLEL_LIMIT ?= 4` и разделение `stop_signal` (`SIGQUIT` vs `SIGTERM`).

### Шаг 5. Обновить `tools/tests/compose-prod-hardening.sh` и создать `tools/tests/production-storage-init.sh`
1. В `tools/tests/compose-prod-hardening.sh`:
   - Важно: в `T13` корневые `compose.prod.yaml` / `compose.prod.files.yaml` ещё не перегенерированы (это произойдёт в `T17`). Убедиться, что `compose-prod-hardening.sh` поддерживает проверку свежесгенерированного временного вывода `tools/bin/compose-prod` (например через флаг/env или временный каталог, а при прогоне по умолчанию после `T17` проверяет корневые файлы — **проверить текущую структуру `compose-prod-hardening.sh`!** Если скрипт уже рендерит во временный файл или сравнивает с корневыми, убедитесь, что тест проходит в `T13` без редактирования корневых `compose.prod*.yaml`!).
   - Обновить `mountedVolume()` (`L103-111`): проверять `volume.nocopy === true` на всех 14 `<id>_storage`, и отсутствие `nocopy` на `pgsql_data` / `redis_data`.
   - Добавить проверку `stop_signal`: ровно 14 `*-http` имеют `SIGQUIT`, 12 `*-worker` и 11 `*-scheduler` имеют `SIGTERM`.
   - Добавить проверку, что `docker/Makefile` не содержит хардкод `COMPOSE_PARALLEL_LIMIT=1` и вызывает `init-storage.php` с `--network=none`.
2. Создать `tools/tests/production-storage-init.sh`:
   - Проверяет `docker/php/init-storage.php` на изолированной временной директории:
     1) Первый запуск создаёт все 10 скелетных каталогов, `.edufy-storage-init.lock` и `.edufy-storage-schema-version` (`v1`).
     2) Предварительно положенный пользовательский файл в `app/private/sentinel.bin` с правами/меткой времени не перезаписывается и не удаляется; повторный запуск идемпотентен (`exit 0`).
     3) Параллельный запуск 4 экземпляров `init-storage.php` на одну директорию безопасно сериализуется через `flock` и все 4 завершаются с `exit 0`.
     4) Негативный контроль: подмена одного из скелетных каталогов на symlink (`ln -s /tmp <dir>/logs`) приводит к отказу `exit 1` (`refusing symlink`).
     5) Проверка `docker/app.Dockerfile` и `tools/bin/image`: `edufy-build` перенесён в `/var/www/html/var/edufy-build/` в Dockerfile и в **обоих** местах `tools/bin/image`, а `tools/bin/image` стейджит `docker/php` и `docker/nginx`.

### Шаг 6. Зафиксировать `canonical_metadata_deltas` для `T17`
В `plan/core-ench/evidence/T13.json` добавить `canonical_metadata_deltas`:
- `target_barrier: "T17"`, `kind: "compose_prod_regenerate"`, `reason: "Updated tools/bin/compose-prod with volume.nocopy and SIGQUIT/SIGTERM split"`, `commands: ["php tools/bin/compose-prod --write", "php tools/bin/compose-prod --write --files", "bash tools/tests/compose-prod-hardening.sh"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без регрессий:**
  - Все проверки безопасности контейнеров в `tools/tests/compose-prod-hardening.sh` (`read_only: true`, `cap_drop: [ALL]`, `no-new-privileges`, изоляция сетей, healthchecks, лимиты БД/Redis).
- **Намеренно обновляется:**
  - `tools/tests/compose-prod-hardening.sh`: `mountedVolume()` переходит на проверку длинного синтаксиса `volume.nocopy: true` для 14 `<id>_storage`, добавляются проверки `stop_signal` (`SIGQUIT` / `SIGTERM`) и `init-storage.php` / `COMPOSE_PARALLEL_LIMIT`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T13

bash tools/tests/compose-prod-hardening.sh \
  2>&1 | tee storage/hybrid/modernization/T13/compose-prod-hardening.log

bash tools/tests/production-storage-init.sh \
  2>&1 | tee storage/hybrid/modernization/T13/production-storage-init.log

php tools/bin/plan-check --verify-diff T13 \
  2>&1 | tee storage/hybrid/modernization/T13/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T13 \
  2>&1 | tee storage/hybrid/modernization/T13/plan-check-evidence.log
```

**Ожидаемые результаты:**
- `compose-prod-hardening.log`: `exit 0` (проверены 14 `nocopy`, 14 `SIGQUIT`, 23 `SIGTERM`, `init-storage`, `COMPOSE_PARALLEL_LIMIT`).
- `production-storage-init.log`: `exit 0` (идемпотентность, сохранение пользовательских данных, конкурентный `flock`, отказ на symlink, проверка `var/edufy-build/` в обоих местах `tools/bin/image`).
- `plan-check --verify-diff T13` и `--verify-evidence T13`: `exit 0` (корневые `compose.prod.yaml` и `compose.prod.files.yaml` НЕ изменены в `T13`!).

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Для уже существующих продакшн-томов `<id>_storage` `init-storage.php` идемпотентно создаёт недостающие скелетные подкаталоги, записывает маркер `v1` и не трогает существующие файлы в `app/private`, `app/public`, `logs`.
  - Если в конкретной среде потребуется снизить параллелизм, `COMPOSE_PARALLEL_LIMIT=1 make -f docker/Makefile prod-up` по-прежнему работает через переопределение переменной `?= 4`.
- **Безопасный откат:**
  - Удаление маркера `.edufy-storage-schema-version` не требуется при откате; возврат `compose-prod` + `Makefile` + `app.Dockerfile` + `tools/bin/image` полностью восстанавливает прежнюю схему сборки и запуска.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T13.json`:

- [ ] В `tools/bin/compose-prod` все 14 `<id>_storage` смонтированы длинным синтаксисом с `volume.nocopy: true`, а `pgsql_data` и `redis_data` оставлены без `nocopy`.
- [ ] `build-report` перенесён в `/var/www/html/var/edufy-build/` в `docker/app.Dockerfile:42` и в **обоих** читателях `tools/bin/image` (`L236` и `L260`), а `tools/bin/image` копирует `docker/php` и `docker/nginx` в build-контекст `$ctx`.
- [ ] `docker/php/init-storage.php` использует `flock` + атомарный version marker `v1`, отклоняет symlinks, **не делает** `chown -R` по пользовательским данным и запускается в `docker/Makefile` из того же admitted digest с `--network=none` и без секретов.
- [ ] Все 14 `*-http` имеют `stop_signal: SIGQUIT`, все 12 `*-worker` и 11 `*-scheduler` — `stop_signal: SIGTERM` (проверено на `compose config --format json` / рендере `compose-prod`).
- [ ] `COMPOSE_PARALLEL_LIMIT` переведён с `1` на `?= 4` только в паре с `nocopy` и `init_production_storage`.
- [ ] Корневые `compose.prod.yaml` и `compose.prod.files.yaml` **не изменены** в `T13` (`plan-check --verify-diff T13` возвращает `exit 0`), а дельта на их перегенерацию записана в `canonical_metadata_deltas` для `T17`.

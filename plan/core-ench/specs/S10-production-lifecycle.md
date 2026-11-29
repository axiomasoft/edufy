# S10: Жизненный цикл Production-контейнеров, `nocopy` Storage, Dir-Mount Secrets, Политики Runtime и Nginx `X-Accel-Redirect`

> **Применяется к задачам:** `T13` (`nocopy` storage initializer + сигналы + параллельный rollout), `T21` (dir-mount секретов + `FileSecrets` + inode-check), `T34` (лимиты FPM/памяти, `cache.serializable_classes`, `TRUSTED_PROXY=local`, `alwaysOnOneServer`, `opcache.file_cache_read_only`), `T43` (Identity `/documentation/` через `X-Accel-Redirect`)
> **Реальные исходники (`6503d7ba6`):**
> - `tools/bin/compose-prod:35-299` (`x-application` `L43-60`, `x-http` `L82-104`, FPM owner-only `L119-125`, `secrets` `L169-183`, `renderProductionCell` `L190-241`, `renderProductionRole` `L261-299`)
> - `docker/Makefile:180-328` (`COMPOSE_PARALLEL_LIMIT=1` `L199`, `prod-up` `L201-210`, `prod-deploy-code` `L268-271`, `prod-doctor` `L291-328`)
> - `docker/app.Dockerfile:1-64` (`build-report` в `/var/www/html/storage/edufy-build/` `L42`, `identity-with-documentation` `L55-61`)
> - `tools/bin/image:90-275` (staging контекста `$ctx` `L94-161`, оба читателя `package-discover.status` `L236` и `L260`)
> - `docker/php/php.ini:1-6` (`memory_limit = 1G` `L6`)
> - `docker/nginx/default.conf:1-47` (`location ^~ /documentation/` `L18-20`, regex `~* \.(...|css|js|...)$` с `public, immutable` `L42-46`)
> - `tools/bin/lib/production-secrets.php:8-70` (имена файлов на хосте: `APP_KEY`, `DB_PASSWORD`, `wire.json`)
> - `packages/runtime/src/FileSecrets.php:12-64` (читает `/run/secrets/{app_key,db_password,wire.json}`)
> - `packages/runtime/src/Service.php:18-38` (пустой `withMiddleware` `L32`)
> - `packages/runtime/src/RuntimeServiceProvider.php:55-267` (`DEFAULTS` `L67-77`, `register()` `L79-127`, `boot()` `L145-184`)
> - `architecture/manifests/resource-budgets.json:10-511` (`school-http` и `content-http`: `4 × 128M = 512M`)
> - `modules/identity/Identity/src/Presentation/Http/DocumentationController.php:12-81`
> - `modules/identity/Identity/src/Presentation/Http/PrivateDocumentation.php:9-59`
> - `docs/.vitepress/config.mts:26` (`router: { prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1' }`)

---

## Часть I. `volume.nocopy`, Идемпотентный `init-storage.php`, `build-report` и Сигналы (`T13`)

### 1.1. Корень проблемы `COMPOSE_PARALLEL_LIMIT=1`

Сейчас в `tools/bin/compose-prod:201` используется короткий синтаксис:
```yaml
  volumes:
    - school_storage:/var/www/html/storage
```
При первом запуске Docker автоматически выполняет copy-up содержимого образа в пустой named volume `<id>_storage`. Когда параллельно стартуют `school-http`, `school-worker` и `school-scheduler`, три контейнера одновременно конкурируют за copy-up одного volume — из-за этого в `docker/Makefile:199` стоял костыль `COMPOSE_PARALLEL_LIMIT=1`, замедляющий выкладку всех 37 контейнеров.

### 1.2. Переход на длинный синтаксис `volume.nocopy: true`

В `tools/bin/compose-prod` (`renderProductionCell()` `L200-202`) заменить короткую запись на длинный синтаксис Compose Specification:

```yaml
  volumes:
    - type: volume
      source: school_storage
      target: /var/www/html/storage
      volume:
        nocopy: true
```

> **Ловушка в `tools/tests/compose-prod-hardening.sh:103-111`:** обновить `mountedVolume()` так, чтобы для `<id>_storage` проверялось `($mount['volume']['nocopy'] ?? false) === true` (а для `pgsql_data` и `redis_data` оставить без `nocopy`, т.к. их инициализируют официальные entrypoint образов PG/Redis).

### 1.3. Перенос `build-report` за пределы volume `storage`

При `volume.nocopy: true` пустой volume монтируется поверх `/var/www/html/storage`, скрывая всё, что лежало в образе внутри `/var/www/html/storage/edufy-build/`!

1. В `docker/app.Dockerfile:42`:
   ```dockerfile
   # БЫЛО:
   # COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/storage/edufy-build/
   # СТАЛО (рядом с /var/www/html/var/private-documentation, вне volume storage):
   COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/var/edufy-build/
   ```
2. В `tools/bin/image` обновить **оба** читателя:
   - `L236`: `/var/www/html/var/edufy-build/package-discover.status`
   - `L260`: `/var/www/html/var/edufy-build/package-discover.status`
3. **Критически важный staging в `tools/bin/image` (`L94-149`):** `tools/bin/image` формирует изолированный build context `$ctx`, в котором сейчас НЕТ каталогов `docker/php/` и `docker/nginx/`! В `T13` добавить в `tools/bin/image` копирование `docker/php` и `docker/nginx` (только файлы конфигов/скриптов, без `Dockerfile`):
   ```php
   foreach (['docker/php', 'docker/nginx'] as $assetDir) {
       if (is_dir("{$root}/{$assetDir}")) {
           @mkdir("{$ctx}/{$assetDir}", 0777, true);
           if (sh(['rsync', '-a', '--exclude=Dockerfile', "{$root}/{$assetDir}/", "{$ctx}/{$assetDir}/"], $out) !== 0) {
               fail("image: staging {$assetDir} failed: {$out}");
           }
       }
   }
   ```
   Это автоматически сделает `docker/php/init-storage.php` (`T13`), `docker/nginx/files-internal.conf` (`T23`), `docker/php/warm-opcache.php` (`T34`) и `docker/nginx/documentation-internal.conf` (`T43`) доступными для `COPY` в `docker/app.Dockerfile`!

### 1.4. Идемпотентный `docker/php/init-storage.php`

Новый файл: `docker/php/init-storage.php`, копируется в образ `docker/app.Dockerfile` в `/usr/local/lib/edufy/init-storage.php` (`chmod 0755`).

#### Контракт выполнения
- Запускается из **того же admitted digest образа сервиса** перед стартом сервисных ролей, строго с:
  - `--network=none`
  - без монтирования секретов и без передачи `APP_KEY`/`DB_PASSWORD`/`*_CREDENTIAL`
  - смонтирован только целевой `<service>_storage:/var/www/html/storage`
  - (при необходимости первичного создания каталогов от `root` или `www-data`: см. ниже — **НИКОГДА не делать рекурсивный `chown -R` по пользовательским данным** `storage/app/private` / `storage/app/public`!).
- Использует эксклюзивный `flock($lockFp, LOCK_EX)` на `/var/www/html/storage/.edufy-storage-init.lock` и version marker `/var/www/html/storage/.edufy-storage-schema-version` (содержимое: `"v1\n"`).

```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

const STORAGE_ROOT = '/var/www/html/storage';
const SCHEMA_VERSION = 'v1';
const REQUIRED_DIRS = [
    'app',
    'app/private',
    'app/public',
    'framework',
    'framework/cache',
    'framework/cache/data',
    'framework/sessions',
    'framework/testing',
    'framework/views',
    'logs',
];

$root = $argv[1] ?? STORAGE_ROOT;
$uid = isset($argv[2]) ? (int) $argv[2] : 33; // www-data
$gid = isset($argv[3]) ? (int) $argv[3] : 33;

if (! is_dir($root)) {
    fwrite(STDERR, "init-storage: storage root missing: {$root}\n");
    exit(1);
}

$lockPath = rtrim($root, '/').'/.edufy-storage-init.lock';
$lockFp = @fopen($lockPath, 'c+');
if (! is_resource($lockFp) || ! flock($lockFp, LOCK_EX)) {
    fwrite(STDERR, "init-storage: cannot acquire lock {$lockPath}\n");
    exit(1);
}

try {
    $markerPath = rtrim($root, '/').'/.edufy-storage-schema-version';
    $currentVersion = is_file($markerPath) ? trim((string) @file_get_contents($markerPath)) : '';
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

    // Точечно создаём только скелетные каталоги; пользовательские файлы внутри НЕ трогаем.
    foreach (REQUIRED_DIRS as $rel) {
        $dir = rtrim($root, '/').'/'.$rel;
        if (is_link($dir)) {
            fwrite(STDERR, "init-storage: refusing symlink at {$dir}\n");
            exit(1);
        }
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            fwrite(STDERR, "init-storage: mkdir failed for {$dir}\n");
            exit(1);
        }
        if ($isRoot) {
            // Только сам скелетный каталог (НЕ рекурсивно!).
            if (fileowner($dir) !== $uid || filegroup($dir) !== $gid) {
                @chown($dir, $uid);
                @chgrp($dir, $gid);
            }
            @chmod($dir, 0775);
        }
    }

    if ($isRoot) {
        if (fileowner($root) !== $uid || filegroup($root) !== $gid) {
            @chown($root, $uid);
            @chgrp($root, $gid);
        }
        @chown($lockPath, $uid);
        @chgrp($lockPath, $gid);
    }

    if ($currentVersion !== SCHEMA_VERSION) {
        $tmp = $markerPath.'.tmp.'.getmypid();
        if (file_put_contents($tmp, SCHEMA_VERSION."\n") === false) {
            fwrite(STDERR, "init-storage: cannot write marker\n");
            exit(1);
        }
        if ($isRoot) {
            @chown($tmp, $uid);
            @chgrp($tmp, $gid);
            @chmod($tmp, 0644);
        }
        if (! rename($tmp, $markerPath)) {
            @unlink($tmp);
            fwrite(STDERR, "init-storage: atomic marker rename failed\n");
            exit(1);
        }
    }
} finally {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}

fwrite(STDOUT, "init-storage: ok ({$root}, ".SCHEMA_VERSION.")\n");
```

#### Интеграция в `docker/Makefile` и ограниченный параллельный rollout
1. Добавить переменную `COMPOSE_PARALLEL_LIMIT ?= 4` и `production_up = COMPOSE_PARALLEL_LIMIT=$(COMPOSE_PARALLEL_LIMIT) compose up -d --wait`.
2. Перед `$(production_up)` в `prod-up` и `prod-deploy-code` выполнять шаг `init_production_storage`: для каждого сервиса (или выбранного `$(SERVICE)`) однократно прогнать `docker run --rm --network=none --user 0:0 --entrypoint php -v <project>_<id>_storage:/var/www/html/storage <admitted_image> /usr/local/lib/edufy/init-storage.php` (где `<project>_<id>_storage` и `<admitted_image>` берутся из `compose config --format json` этого же приватного snapshot — **ноль секретов, ноль сети, тот же admitted digest!**).
   - **Важно:** предварительно создать named volumes (`compose up --no-start` не нужен; достаточно `docker volume create --label com.docker.compose.project=... --label com.docker.compose.volume=<id>_storage <volume_name>` ИЛИ использовать имя volume из `config['volumes'][$id.'_storage']['name']`!).

### 1.5. Разделение `stop_signal`: `SIGQUIT` vs `SIGTERM`

| Роль | Кол-во сервисов | Базовый процесс | Целевой `stop_signal` | Обоснование |
|---|---|---|---|---|
| `*-http` | 14 | `serversideup/php:8.5-fpm-nginx` + S6 Overlay (`nginx` + `php-fpm`) | **`SIGQUIT`** | Graceful drain активных HTTP/FastCGI запросов без обрыва 502 (в `serversideup` S6/FPM/Nginx штатный graceful stop — `SIGQUIT`). |
| `*-worker` | 12 | `php artisan queue:work` | **`SIGTERM`** | Laravel `queue:work` ловит `SIGTERM` через `pcntl`, доделывает текущую джобу и чисто выходит. |
| `*-scheduler` | 11 | `php artisan schedule:work` | **`SIGTERM`** | Laravel `schedule:work` ловит `SIGTERM` и завершает текущий тик. |

В `tools/bin/compose-prod`:
- В `x-application` оставить `stop_signal: SIGTERM` (для `worker` и `scheduler`).
- В `x-http` (`L82-104`) добавить `stop_signal: SIGQUIT`.
- В `renderProductionRole()` (`L264`) для `http` проверить порядок YAML-merge (`<<: [*http, *{$id}]` — первый в списке имеет приоритет, но для 100% детерминированности во всех версиях Compose явно вывести `    stop_signal: SIGQUIT` в теле `{$id}-http:` или убедиться через `docker compose config --format json`, что у всех 14 `*-http` стоит `"stop_signal": "SIGQUIT"`, а у 12 `*-worker` и 11 `*-scheduler` — `"stop_signal": "SIGTERM"`).

---

## Часть II. Dir-Mount Секретов, Согласование `FileSecrets` и Inode Check (`T21`)

### 2.1. Почему file-level `secrets:` ломают ротацию

В `tools/bin/compose-prod:170-183,203-209` `compose.prod.files.yaml` использует одиночные файловые бинд-маунты через top-level `secrets:` (`target: app_key`, `target: db_password`, `target: wire.json`). В Linux bind-mount одного файла привязан к **inode**: при атомарной ротации секрета на хосте (`write tmp -> rename -> APP_KEY`) хост получает новый inode, а запущенный контейнер продолжает видеть **старый удалённый inode** до пересоздания контейнера.

### 2.2. Целевой формат `compose.prod.files.yaml` (Read-Only Dir-Mount)

1. Для каждого сервиса `<id>` (`14` приложений) в `renderProductionCell()` при `$files === true` **убрать** блок `secrets:` и добавить в `volumes:` read-only directory bind-mount **только каталога этого сервиса**:
   ```yaml
     volumes:
       - type: volume
         source: school_storage
         target: /var/www/html/storage
         volume:
           nocopy: true
       - type: bind
         source: ${EDUFY_SECRETS_DIR:?Set EDUFY_SECRETS_DIR}/school
         target: /run/secrets/school
         read_only: true
         bind:
           create_host_path: false
   ```
   И в `environment:` добавить:
   ```yaml
       EDUFY_RUNTIME_SECRET_FILES: '1'
       EDUFY_RUNTIME_SECRETS_DIR: /run/secrets/school
   ```
2. Для `pgsql` в `compose.prod.files.yaml` также использовать dir-mount каталога `${EDUFY_SECRETS_DIR:?Set EDUFY_SECRETS_DIR}/pgsql` → `/run/secrets/pgsql` (`read_only: true`, `bind.create_host_path: false`) и `POSTGRES_PASSWORD_FILE: /run/secrets/pgsql/POSTGRES_PASSWORD` (убрав top-level секцию `secrets:` целиком!).
3. **Изоляция каталогов:** контейнер `school-*` видит ТОЛЬКО `${EDUFY_SECRETS_DIR}/school` (никогда корень `${EDUFY_SECRETS_DIR}`, никогда `release/*`, никогда секреты других сервисов!).
4. В `tools/bin/lib/production-secrets.php`:
   - На хосте файлы внутри `${EDUFY_SECRETS_DIR}/<id>/` имеют канонические имена `APP_KEY`, `DB_PASSWORD`, `wire.json` (режим `0444`, каталог `0700` или `0711`/`0550` — проверить права, чтобы `uid 33` внутри контейнера мог читать файлы внутри dir-mount! **КРИТИЧНАЯ ЛОВУШКА:** если каталог `${EDUFY_SECRETS_DIR}/<id>` имеет права `0700` и принадлежит `root` на хосте, контейнер под `uid 33 (www-data)` получит `EACCES` при чтении `/run/secrets/<id>/APP_KEY`! Для одиночного file-mount ядро не требовало `x` на родительском каталоге контейнера, а для dir-mount `www-data` обязан иметь право traverse/read на каталог, например `0555`/`0755` или `0750` с группой `33`, пока родитель `${EDUFY_SECRETS_DIR}` имеет `0700` или `0711` на хосте!).
   - Зафиксировать права в `tools/bin/lib/production-secrets.php` и `tools/tests/production-secrets.sh`:
     - корень `${EDUFY_SECRETS_DIR}`: `0700` (или `0711` если контейнерный userns требует traverse — проверять на живом `docker run --user 33:33` в `tools/tests/production-secrets.sh`!);
     - подкаталог `${EDUFY_SECRETS_DIR}/<service>` (и `pgsql`): права, доступные `uid 33` (напр. `0755` внутри приватного корня `0700` либо `0710` + `gid 33`), без symlinks и без `world-writable`;
     - подкаталог `${EDUFY_SECRETS_DIR}/release`: строго `0700`, файлы `0400`/`0600` (никогда не монтируется в контейнеры!).

### 2.3. Выравнивание `packages/runtime/src/FileSecrets.php`

Обновить `FileSecrets::load(?string $directory = null): void`:
1. Разрешение директории по приоритету:
   - Явный аргумент `$directory` (используется в unit-тестах);
   - Env `EDUFY_RUNTIME_SECRETS_DIR` (в `compose.prod.files.yaml` = `/run/secrets/<service>`);
   - Fallback `/run/secrets`.
2. Канонические имена файлов с обратной совместимостью:
   - `APP_KEY`: сначала ищет `{$dir}/APP_KEY`, если нет — fallback на `{$dir}/app_key`;
   - `DB_PASSWORD` (при `DB_CONNECTION=pgsql`): сначала `{$dir}/DB_PASSWORD`, fallback на `{$dir}/db_password`;
   - `wire.json`: `{$dir}/wire.json`.
   - Если оба файла (и uppercase, и lowercase) существуют одновременно с разным содержимым → `throw new RuntimeException('Ambiguous duplicate secret file: APP_KEY/app_key.')` (fail-closed!).
3. В `packages/runtime/tests/FileSecretsTest.php` покрыть: dir-mount uppercase (`APP_KEY`, `DB_PASSWORD`, `wire.json`), legacy lowercase fallback (`app_key`, `db_password`), `EDUFY_RUNTIME_SECRETS_DIR`, и fail-closed при конфликтующих дубликатах.

### 2.4. Helper `tools/bin/lib/secret-mount-check.php` и интеграция в `prod-doctor`

Создать `tools/bin/lib/secret-mount-check.php`:
- Принимает `compose config --format json` (или проверяет каждый запущенный контейнер из `prod-doctor` когда `EDUFY_SECRET_MODE=files`):
  1. **Проверка типа монтирования через `docker inspect`:** в `.Mounts` контейнера `<service>-*` присутствует `Type == "bind"`, `Destination == "/run/secrets/<service>"`, `RW == false`, и **НЕТ** одиночных file-mount к `APP_KEY`/`DB_PASSWORD`/`wire.json` и **НЕТ** монтирования корня `${EDUFY_SECRETS_DIR}` или `release/`.
  2. **Проверка совпадения inode (host vs container):** для каждого ожидаемого файла (`APP_KEY`, `wire.json`, и `DB_PASSWORD` для owner; `POSTGRES_PASSWORD` для `pgsql`) сравнивает `stat -c '%d:%i'` (или `stat()['ino']` + sha256 содержимого) на хосте `${EDUFY_SECRETS_DIR}/<service>/<file>` и внутри контейнера `docker exec <container> php -r 'echo fileinode($argv[1]);' /run/secrets/<service>/<file>` (для `pgsql`: `stat -c '%i'`).
  3. При несовпадении inode (stale file-mount или рассинхрон ротации) или `RW == true` → печатает `FAIL: <service> secret mount drift (<file>)` и выходит с кодом `1`!
- В `docker/Makefile` в цели `prod-doctor` (`L291-328`): когда `EDUFY_SECRET_MODE=files`, вызывать `$(PROD_PHP) tools/bin/lib/secret-mount-check.php` для каждого проверенного контейнера (не печатая содержимое секретов в stdout/stderr!).

---

## Часть III. Ресурсные бюджеты, Память, Сериализация, Trusted Proxies, Scheduler и OPcache (`T34`)

### 3.1. Арифметика памяти и `PHP_FPM_PM_MAX_CHILDREN` для всех 14 HTTP-сервисов

#### Критическая ошибка в текущем `compose-prod` + `php.ini`
1. `tools/bin/compose-prod:119`: `if ($role === 'http' && $manifest['kind'] === 'owner')` пропускает BFF (`admin-http` и `student-http`), оставляя им неограниченный дефолт PHP-FPM!
2. `docker/php/php.ini:6`: `memory_limit = 1G` — превышает 512M cgroup-лимит контейнера в 2 раза!
3. **Арифметическая ловушка `4 × 128M = 512M`:**
   - В `architecture/manifests/resource-budgets.json`: `school-http` и `content-http` имеют `max_concurrent_processes = 4` и `php_memory_mb = 128`.
   - `4 × 128 MiB = 512 MiB` → остаётся **0 MiB** запаса на Nginx, PHP-FPM master, OPcache SHM (`64-128 MiB`), S6 overlay и буферы ОС! Под пиком контейнер гарантированно ловит OOMKill (`exit 137`).

#### Целевая формула бюджета (обязательна в `tools/bin/compose-prod` и проверяется в `compose-prod-hardening.sh`)

```text
container_memory_mb(http) = ceil_to_64( (pm_max_children * php_memory_mb) + overhead_mb )
  где overhead_mb = 256 MiB (Nginx + FPM master + OPcache SHM 128M + S6 + glibc/kernel headroom)

Примеры расчёта:
- pm_max_children = 2, php_memory_mb = 128 -> 2*128 + 256 = 512M   (12 сервисов включая admin-http, student-http)
- pm_max_children = 4, php_memory_mb = 128 -> 4*128 + 256 = 768M   (school-http, content-http)

container_memory_mb(worker / scheduler):
- worker:    --memory=256 (и PHP_MEMORY_LIMIT=256M) + overhead 256M = 512M
- scheduler: PHP_MEMORY_LIMIT=256M + overhead 256M = 512M
```

#### Конкретные правки
1. **`tools/bin/compose-prod`:**
   - Убрать условие `&& $manifest['kind'] === 'owner'` в `L119`: **все 14 `*-http`** (12 owners + `admin` + `student`) читают `max_concurrent_processes` и `php_memory_mb` из `architecture/manifests/resource-budgets.json` и получают:
     - `PHP_FPM_PM_MAX_CHILDREN: '<limit>'`
     - `PHP_MEMORY_LIMIT: '<php_memory_mb>M'` (например `'128M'`)
     - `deploy.resources.limits.memory: '<computed>M'` (`768M` для `school-http`/`content-http`, `512M` для остальных `*-http` с `limit=2`).
   - Для `worker` и `scheduler`: выставлять `PHP_MEMORY_LIMIT: '256M'` (совпадает с `--memory=256` у `queue:work` и `php_memory_mb: 256` в `resource-budgets.json`), `deploy.resources.limits.memory: 512M`.
2. **`docker/php/php.ini`:**
   - Убрать опасный хардкод `memory_limit = 1G`: заменить на безопасный дефолт `memory_limit = 256M` (в контейнерах `serversideup` также поддерживает `PHP_MEMORY_LIMIT`, который переопределяет INI на `128M` для HTTP и `256M` для CLI/worker; либо передавать `-d memory_limit=256M` / `PHP_INI` env-переменную и проверять `php -i | grep memory_limit` в `compose-prod-hardening.sh`!).
   - Убедиться, что `upload_max_filesize = 200M` и `post_max_size = 200M` не конфликтуют с `Files` (макс. чанк/файл ≤ 32 MiB; при потоковой обработке PHP не держит весь body в `memory_limit`).

### 3.2. Защита от PHP Object Injection: `cache.serializable_classes = false`

В `packages/runtime/src/RuntimeServiceProvider.php` (`register()` `L79-91`):
```php
// Запрет произвольной десериализации классов из Redis/DB cache (защита от POP-цепочек при компрометации Redis).
// При необходимости конкретных value-классов используется явный allowlist, но по умолчанию — false.
if ($config->get('cache.serializable_classes') === null) {
    $config->set('cache.serializable_classes', false);
}
```
> **Внимание:** проверить в `RuntimePolicyTest.php`, что `Cache::put('k', ['a' => 1])` / `Cache::get('k')` работает штатно со скалярами/массивами, а попытка десериализовать произвольный PHP-объект из кэша превращает его в `__PHP_Incomplete_Class` (не вызывая `__wakeup`/`__destruct` гаджетов!). Если какой-то сервис хранит в кэше `CarbonImmutable` или конкретный DTO — проверить все тесты (`RuntimeTest` + BFF/owner cache), при нужде документировать строго закрытый список классов.

### 3.3. `TRUSTED_PROXY=local` и явный `$middleware->trustProxies(...)`

В `packages/runtime/src/Service.php:32`:
Сейчас `->withMiddleware(static function (Middleware $middleware): void {})` пустой! В продакшне за обратным TLS-прокси Laravel не доверяет `X-Forwarded-Proto: https`, из-за чего `Request::isSecure()` возвращает `false` и ломаются `SESSION_SECURE_COOKIE`, редиректы и генерация HTTPS URL.

Заменить `L32` на явную конфигурацию:
```php
->withMiddleware(static function (Middleware $middleware): void {
    $trusted = getenv('TRUSTED_PROXY');
    if ($trusted === false || trim($trusted) === '') {
        return;
    }
    $value = trim($trusted);
    // 'local' — стандартный безопасный профиль для приватной docker/RFC1918/loopback сети за TLS-прокси.
    // Запрещено молча доверять '*' без явного указания.
    $proxies = match (strtolower($value)) {
        'local' => ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1', 'fc00::/7'],
        'none', 'off', 'false' => null,
        default => array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== '')),
    };
    if ($proxies !== null && $proxies !== []) {
        $middleware->trustProxies(
            at: $proxies,
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO,
        );
    }
})
```
И в `tools/bin/compose-prod` (`x-runtime-env`) + `docker/production.env.example`:
- Добавить `TRUSTED_PROXY: ${TRUSTED_PROXY:-local}`.
- **Безопасность:** запрос с внешнего публичного IP (не из RFC1918/loopback) с поддельным `X-Forwarded-Proto: https` / `X-Forwarded-For` НЕ должен приниматься как доверенный (проверяется в `RuntimePolicyTest.php`!).

### 3.4. Защита планировщика: `Schedule::alwaysOnOneServer()`

В `packages/runtime/src/RuntimeServiceProvider.php` (`boot()`):
При работе в `console` / `scheduler` (и в любом окружении с планировщиком):
```php
if (class_exists(\Illuminate\Console\Scheduling\Schedule::class)
    && method_exists(\Illuminate\Console\Scheduling\Schedule::class, 'alwaysOnOneServer')) {
    \Illuminate\Console\Scheduling\Schedule::alwaysOnOneServer();
}
```
> **Проверка версии Laravel:** перед вызовом проверить наличие метода `alwaysOnOneServer()` в установленной версии `illuminate/console`. Если метод доступен (Laravel 12/13) — вызывать напрямую; если в текущей минорной версии метод отсутствует — применить через `$this->app->afterResolving(Schedule::class, ...)` обёртку/хук на все зарегистрированные события (`$event->onOneServer()`). Проверить тестом в `RuntimePolicyTest.php`, что зарегистрированная в `Schedule` задача автоматически получает `$event->onOneServer === true`!

### 3.5. `opcache.file_cache_read_only=1` и `docker/php/warm-opcache.php`

Поскольку все продакшн-контейнеры запускаются с `read_only: true`, файловый OPcache необходимо прогревать **на этапе сборки образа** и переводить в read-only режим в runtime:

1. Создать `docker/php/warm-opcache.php` (скрипт build-time прогрева):
   ```php
   #!/usr/bin/env php
   <?php

   declare(strict_types=1);

   $classmapPath = '/var/www/html/vendor/composer/autoload_classmap.php';
   if (! is_file($classmapPath)) {
       fwrite(STDERR, "warm-opcache: missing classmap {$classmapPath}\n");
       exit(1);
   }
   if (! function_exists('opcache_compile_file')) {
       fwrite(STDERR, "warm-opcache: opcache extension not active\n");
       exit(1);
   }

   /** @var array<string, string> $classmap */
   $classmap = require $classmapPath;
   $compiled = 0;
   $skipped = 0;
   foreach (array_unique(array_values($classmap)) as $file) {
       if (! is_file($file) || ! str_ends_with($file, '.php')) {
           continue;
       }
       // Пропускаем файлы с несовместимыми/тестовыми stub-ами, если compile вернул false.
       if (@opcache_compile_file($file)) {
           $compiled++;
       } else {
           $skipped++;
       }
   }
   fwrite(STDOUT, "warm-opcache: compiled={$compiled} skipped={$skipped}\n");
   if ($compiled === 0) {
       fwrite(STDERR, "warm-opcache: zero files compiled\n");
       exit(1);
   }
   ```
2. В `docker/app.Dockerfile` (в стадии `runtime`, до `USER www-data`):
   ```dockerfile
   COPY --chmod=755 docker/php/warm-opcache.php /usr/local/lib/edufy/warm-opcache.php
   RUN mkdir -p /var/cache/php-opcache \
    && php -d opcache.enable_cli=1 \
           -d opcache.file_cache=/var/cache/php-opcache \
           -d opcache.file_cache_only=0 \
           -d opcache.file_cache_read_only=0 \
           -d opcache.validate_timestamps=0 \
           /usr/local/lib/edufy/warm-opcache.php \
    && chown -R root:root /var/cache/php-opcache \
    && chmod -R a=rX /var/cache/php-opcache
   ```
3. В `docker/php/php.ini` (или отдельном runtime INI в образе):
   ```ini
   opcache.enable = 1
   opcache.validate_timestamps = 0
   opcache.file_cache = /var/cache/php-opcache
   opcache.file_cache_read_only = 1
   opcache.memory_consumption = 128
   opcache.interned_strings_buffer = 16
   opcache.max_accelerated_files = 20000
   ```
   > **Почему `file_cache_read_only=1` критичен при `read_only: true`:** без него PHP пытается перезаписывать `.bin` файлы на read-only rootfs, генерируя warnings/ошибки EROFS при промахе кэша; с `file_cache_read_only=1` и `chmod a=rX` кэш неизменяем, безопасен (нельзя отравить на диске в runtime) и ускоряет холодный старт FPM/CLI!

---

## Часть IV. Отдача приватной документации Identity `/documentation/` через Nginx `X-Accel-Redirect` (`T43`)

### 4.1. Текущая проблема и главная ловушка Nginx

Сейчас `DocumentationController::show()` (`L22-33`) проверяет живую админ-сессию, после чего `PrivateDocumentation::read()` (`L40-51`) читает весь файл с диска в PHP-строку через `file_get_contents($target)`, считает `hash('sha256', $contents)` и возвращает `response($contents, ...)` через PHP-FPM (занимая FPM-воркер и RAM на каждый JS/CSS/HTML ассет VitePress!).

#### КРИТИЧЕСКАЯ ЛОВУШКА NGINX (`^~` ОБЯЗАТЕЛЕН!)
Посмотрите на `docker/nginx/default.conf:42-46`:
```nginx
    location ~* \.(jpg|jpeg|png|gif|ico|css|js|svg|woff|woff2|ttf|eot)$ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        access_log off;
    }
```
В Nginx регулярные выражения (`location ~* ...`) имеют **более высокий приоритет**, чем обычный префиксный `location /_internal_docs/`!
- Если написать `location /_internal_docs/` **БЕЗ `^~`**, то при `X-Accel-Redirect: /_internal_docs/assets/app.js` Nginx перенаправит внутренний запрос в `location ~* \.(...|js)$`!
- В результате приватный JS/CSS ассет: (a) будет искаться в `/var/www/html/public/_internal_docs/...` → 404, ЛИБО (если бы совпал root) уйдёт с заголовком **`Cache-Control: public, immutable`** в общие кэши/прокси!
- Модификатор **`location ^~ /_internal_docs/`** останавливает поиск regex-локаций после совпадения префикса, гарантируя, что ВСЕ файлы документации (`.html`, `.js`, `.css`, `.png`, `.svg`, `.woff2`, `.json`) обслуживаются строго внутренним блоком с `private, no-store`!

### 4.2. Конфигурация `docker/nginx/documentation-internal.conf`

Создать `docker/nginx/documentation-internal.conf`:

```nginx
# Private Identity documentation served ONLY after live admin auth via X-Accel-Redirect.
# ^~ is MANDATORY to prevent regex static location (~* \.(js|css|...)) from hijacking
# internal redirects and attaching Cache-Control: public, immutable.
location ^~ /_internal_docs/ {
    internal;
    alias /var/www/html/var/private-documentation/site/;
    default_type application/octet-stream;

    # Never cache private documentation in shared proxies or browser disk cache.
    add_header Cache-Control "private, no-store" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cross-Origin-Resource-Policy "same-origin" always;
    add_header Referrer-Policy "no-referrer" always;

    # Never follow symlinks escaping the built documentation tree.
    disable_symlinks on from=/var/www/html/var/private-documentation/site;
}
```

#### Подключение в `docker/app.Dockerfile` (стадия `identity-with-documentation` `L55-61`)
```dockerfile
FROM runtime AS identity-with-documentation
USER root
RUN --mount=type=bind,source=private-documentation,target=/tmp/private-documentation \
    mkdir -p /var/www/html/var \
    && cp -R /tmp/private-documentation /var/www/html/var/private-documentation \
    && chmod -R a=rX /var/www/html/var/private-documentation
COPY --chmod=644 docker/nginx/documentation-internal.conf /etc/nginx/edufy-snippets/documentation-internal.conf
RUN mkdir -p /etc/nginx/server-opts.d \
    && cp /etc/nginx/edufy-snippets/documentation-internal.conf /etc/nginx/server-opts.d/90-documentation-internal.conf \
    && sed -i '/location \^~ \/documentation\//i\    include /etc/nginx/edufy-snippets/documentation-internal.conf;' /etc/nginx/conf.d/default.conf \
    && nginx -t
USER www-data
```
> **Проверка `add_header` наследования в Nginx:** при `X-Accel-Redirect` заголовки `Content-Type` и `Content-Security-Policy` из ответа PHP **сохраняются** Nginx (кроме случаев, когда сам `location` переопределяет тот же заголовок). `Cache-Control: private, no-store` выставляется и в PHP-ответе, и в `documentation-internal.conf` с `always` — двойная страховка!

### 4.3. Изменения в `DocumentationController.php` и `PrivateDocumentation.php`

1. **`DocumentationController::show()` (`L22-33`):**
   - Живая проверка сессии (`$this->sessions->current($request)`) и прав платформенного администратора (`$accounts->isPlatformAdministrator($session->account_id)`) **ОБЯЗАНА** выполняться до любого вызова `$site->read(...)` (как сейчас в `L24-30`).
   - В неаутентифицированных/неавторизованных ветках (`302` / `403`) также добавлять `Cache-Control: private, no-store` и **никогда** не выставлять `X-Accel-Redirect`.
2. **`PrivateDocumentation::read()` (`L13-52`):**
   - Сохранить **100% существующих проверок безопасности** ДО формирования ответа:
     - `realpath($this->root) === $this->root`, наличие `manifest.json` и `site/`;
     - нормализация `$file` и проверка `self::safePath($file)` (никаких `..`, `%2e`, `\0`, ведущих `/`);
     - сверка `$entry` в `manifest.json` (существование, совпадение `$entry['mime'] === $mime`, валидный 64-hex `sha256`);
     - `realpath($target) === $target && is_file($target)` (защита от symlink escape и traversal).
   - **Режим выдачи (управляется явным конфигом/флагом `identity.documentation.accel_redirect`, например env `IDENTITY_DOCS_X_ACCEL_REDIRECT=true` в `identity-http`, `false` в PHPUnit без Nginx по умолчанию либо включается явно в тестах):**
     - **Когда `X-Accel-Redirect` включён (production `identity-http`):**
       - Проверить целостность без чтения всего файла в PHP-память: `hash_equals($entry['sha256'], (string) hash_file('sha256', $target))` (либо опциональный быстрый `is_readable($target)` если образ иммутабельный и `net.edufy.private-documentation-manifest` уже верифицирован при admission — **рекомендуется `hash_file('sha256', $target)`**, который работает потоково в C без аллокации буфера в PHP heap!).
       - Кодирование URI для `X-Accel-Redirect`: `'/_internal_docs/' . implode('/', array_map('rawurlencode', explode('/', $file)))` (важно для VitePress чанков с `@` и пробелами!).
       - Вернуть пустое тело (`response('', 200, $headers)`):
         ```php
         $headers = [
             'Content-Type' => $mime,
             'Cache-Control' => 'private, no-store',
             'X-Content-Type-Options' => 'nosniff',
             'Cross-Origin-Resource-Policy' => 'same-origin',
             'Referrer-Policy' => 'no-referrer',
             'X-Accel-Redirect' => '/_internal_docs/'.implode('/', array_map('rawurlencode', explode('/', $file))),
             'X-Accel-Buffering' => 'no',
         ];
         if (str_starts_with($mime, 'text/html;')) {
             $headers['Content-Security-Policy'] = "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:";
         }
         ```
     - **Когда `X-Accel-Redirect` выключен (локальные PHPUnit без Nginx):**
       - Потоковый `BinaryFileResponse` / `StreamedResponse` с тем же `Cache-Control: private, no-store`, `Content-Type`, CSP и `hash_file('sha256', $target)`.
3. **Сохранение VitePress `prefetchLinks: false`:**
   - В `docs/.vitepress/config.mts:26` **НЕ трогать** `router: { prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1' }` — оно остаётся `false` для приватной сборки (иначе браузер шлёт шторм prefetch-запросов, каждый из которых бьёт по auth в `DocumentationController`).

### 4.4. Тесты (`PrivateDocumentationTest.php` и `tools/tests/documentation-acceleration.sh`)

1. `PrivateDocumentationTest.php`:
   - При включённом `accel_redirect = true`: авторизованный платформенный админ получает `200`, пустое тело `''`, `X-Accel-Redirect: /_internal_docs/...`, `Cache-Control: private, no-store`, `Content-Type`, `CSP` (для HTML).
   - Гость (`302 /documentation/login`) и не-админ (`403`) **никогда** не получают заголовок `X-Accel-Redirect`.
   - Попытки path traversal (`../manifest.json`, `..%2fmanifest.json`), отсутствующий в `manifest.json` файл и подменённый symlink возвращают `404` без `X-Accel-Redirect`.
2. `tools/tests/documentation-acceleration.sh`:
   - Проверяет `documentation-internal.conf`: наличие `location ^~ /_internal_docs/`, `internal;`, `Cache-Control "private, no-store" always;`, `X-Content-Type-Options "nosniff" always;`, `disable_symlinks`.
   - Проверяет (при наличии Docker/nginx или через live `identity-http` тест): прямой HTTP-запрос `GET /_internal_docs/index.html` и `GET /_internal_docs/assets/app.js` возвращает **`404`** (внешний доступ запрещён!); запрос `GET /documentation/assets/*.js` через авторизованную сессию возвращает **`200`** с телом от Nginx и **`Cache-Control: private, no-store`** (НЕ `public, immutable`!).
   - Проверяет, что `docs/.vitepress/config.mts` по-прежнему содержит `prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1'`.

---

## Чеклист ловушек ревьюера (`S10`)

- [ ] `T13`: `tools/bin/compose-prod` использует `volume.nocopy: true` на всех 14 `<id>_storage`, а `build-report` перенесён в `/var/www/html/var/edufy-build/` в `app.Dockerfile` и в **обоих** местах `tools/bin/image` (`L236` и `L260`).
- [ ] `T13`: `init-storage.php` использует `flock` + version marker, НЕ делает `chown -R` по пользовательским данным, запускается из того же admitted digest с `--network=none` и без секретов.
- [ ] `T13`: все 14 `*-http` имеют `stop_signal: SIGQUIT`, все 12 `*-worker` и 11 `*-scheduler` — `stop_signal: SIGTERM`.
- [ ] `T13`: `COMPOSE_PARALLEL_LIMIT` снят с `1` до ограниченного `4` (только после внедрения `nocopy` + `init-storage.php`).
- [ ] `T21`: `compose.prod.files.yaml` монтирует `/run/secrets/<service>:ro` с `create_host_path: false`, контейнер под `uid 33` реально читает `APP_KEY`/`DB_PASSWORD`/`wire.json`, и НЕ видит чужие сервисы или `release/`.
- [ ] `T21`: `prod-doctor` вызывает `secret-mount-check.php`, который сверяет host vs container inode и падает при file-mount / `RW=true` / inode drift (не печатая значения секретов).
- [ ] `T34`: BFF (`admin-http`, `student-http`) получают `PHP_FPM_PM_MAX_CHILDREN`; для `school-http`/`content-http` (`4 × 128M`) лимит контейнера поднят до `768M` (не `512M`!), а `docker/php/php.ini` больше не содержит `memory_limit = 1G`.
- [ ] `T34`: `cache.serializable_classes = false`, `TRUSTED_PROXY=local` НЕ доверяет внешним публичным IP, `Schedule::alwaysOnOneServer()` активен, `opcache.file_cache_read_only=1` прогрет в образе.
- [ ] `T43`: в `documentation-internal.conf` стоит `location ^~ /_internal_docs/` (с модификатором **`^~`**!) и `internal;`, прямой `GET /_internal_docs/...` даёт `404`, а `GET /documentation/...js` отдаёт `Cache-Control: private, no-store` (а не `public, immutable`).

---
id: T34
slug: production-resource-and-runtime-policy
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S10, S11]
audits: [OPS, NEW]
evidence: plan/core-ench/evidence/T34.json
log_dir: storage/hybrid/modernization/T34
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T34: Ресурсные бюджеты Production (14 HTTP), `php.ini`, `cache.serializable_classes`, `TRUSTED_PROXY=local`, `alwaysOnOneServer` и OPcache `file_cache_read_only`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` (после волн `T13`/`T21`) в производственном профиле и шасси `packages/runtime` остаются шесть критических дефектов памяти, безопасности и стабильности запуска под `read_only: true`:

1. **Отсутствие `PHP_FPM_PM_MAX_CHILDREN` у обоих BFF:** `tools/bin/compose-prod:119` содержит условие `if ($role === 'http' && $manifest['kind'] === 'owner')`, из-за чего `admin-http` и `student-http` не получают лимит PHP-FPM воркеров из `architecture/manifests/resource-budgets.json` и работают с неограниченным дефолтом.
2. **Арифметическая ловушка OOMKill на `school-http` и `content-http`:** `tools/bin/compose-prod:58` задаёт единый `deploy.resources.limits.memory: 512M` для всех ролей, тогда как в `architecture/manifests/resource-budgets.json:11-18,92-99` для `school` и `content` задано `max_concurrent_processes: 4` и `php_memory_mb: 128`. Произведение `4 × 128 MiB = 512 MiB` оставляет `0 MiB` запаса на Nginx, PHP-FPM master, OPcache SHM (`128 MiB`), S6 overlay и буферы ОС, гарантируя OOMKill (`exit 137`) под нагрузкой.
3. **Завышенный `memory_limit` в PHP INI:** `docker/php/php.ini:6` задаёт `memory_limit = 1G`, что в 2 раза превышает cgroup-лимит контейнера `512M` и не согласовано с `--memory=256` у `worker` (`tools/bin/compose-prod:271`) и `php_memory_mb: 128` у `http`.
4. **Незащищённая десериализация кэша:** в `packages/runtime/src/RuntimeServiceProvider.php:79-127` не устанавливается `cache.serializable_classes = false`, что оставляет поверхность PHP Object Injection (POP-цепочки) при компрометации общего Redis.
5. **Пустая конфигурация Trusted Proxies:** в `packages/runtime/src/Service.php:32` стоит пустой `->withMiddleware(static function (Middleware $middleware): void {})`. За обратным TLS-прокси Laravel игнорирует `X-Forwarded-Proto: https`, ломая `Request::isSecure()` и `SESSION_SECURE_COOKIE`.
6. **Отсутствие глобальной защиты планировщика и read-only OPcache:** в `packages/runtime/src/RuntimeServiceProvider.php:145-184` не включён `Schedule::alwaysOnOneServer()`, а `docker/app.Dockerfile:35-53` не прогревает файловый OPcache на этапе сборки и не включает `opcache.file_cache_read_only = 1` для контейнеров с `read_only: true`.

**Цель задачи:** устранить все шесть дефектов в генераторе `compose-prod`, образе `app.Dockerfile`, `php.ini` и `packages/runtime`, не редактируя `GEN`-файлы `compose.prod.yaml` / `compose.prod.files.yaml` (они пересобираются на барьере `T41`).

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5 (контракт `write_scope`, `canonical_metadata_deltas`, формат `plan/core-ench/evidence/T34.json`).
- `plan/core-ench/specs/S10-production-lifecycle.md` — Часть III (§3.1–§3.5: арифметика памяти, `PHP_FPM_PM_MAX_CHILDREN`, `cache.serializable_classes`, `TRUSTED_PROXY=local`, `Schedule::alwaysOnOneServer()`, `warm-opcache.php`, `opcache.file_cache_read_only=1`) и чеклист `T34`.
- `plan/core-ench/specs/S11-student-and-session-security.md` — Часть III (§3.1: согласование `SESSION_SECURE_COOKIE` с `TRUSTED_PROXY=local`).
- `plan/core-ench/decisions.md` — `D09`.
- `read_scope`:
  - `architecture/manifests/resource-budgets.json` (проверить наличие `http`-аллокаций для всех 14 сервисов, включая `student`, добавленный в `T09`, и `admin`).
- Проверить статус предшествующего барьера `plan/core-ench/evidence/T33.json` (`status === "done"`).

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `tools/bin/compose-prod`
- `docker/php/php.ini`
- `docker/app.Dockerfile`
- `packages/runtime/src/Service.php`
- `packages/runtime/src/RuntimeServiceProvider.php`
- `packages/runtime/tests/RuntimeTest.php`
- `tools/tests/compose-prod-hardening.sh`
- `docker/production.env.example`

### Разрешено создать (`create`)
- `docker/php/warm-opcache.php`
- `packages/runtime/tests/RuntimePolicyTest.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T34.json`

### Только для чтения (`read_scope`)
- `architecture/manifests/resource-budgets.json`

### Не трогать / Out-of-Scope
- **НЕ редактировать `compose.prod.yaml` и `compose.prod.files.yaml`** — это `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`, их перегенерация выполняется строго на барьере `T41` (записать в `canonical_metadata_deltas`).
- **НЕ редактировать `architecture/manifests/resource-budgets.json`** — `student` уже добавлен в `T09`; в `T34` файл используется строго в режиме чтения.
- **НЕ редактировать `apps/student/src/StudentServiceProvider.php`** (принадлежал `T21`) и `docker/nginx/documentation-internal.conf` (принадлежит `T43`).
- **НЕ трогать** файлы задач волны 9 (`T35`, `T36`, `T37`, `T38`, `T39`, `T40`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Бюджеты памяти и `PHP_FPM_PM_MAX_CHILDREN` для всех 14 HTTP в `tools/bin/compose-prod`
1. Прочитать `architecture/manifests/resource-budgets.json` и собрать карту аллокаций по паре `(runtime, process)` с полями `max_concurrent_processes` и `php_memory_mb`.
2. Реализовать вспомогательную функцию расчёта лимита памяти контейнера по формуле `S10` §3.1:
   - Константа `OVERHEAD_MB = 256` (Nginx + FPM master + OPcache SHM 128M + S6 + ОС).
   - `ceilTo64(int $mb): int => (int) (ceil($mb / 64) * 64)`.
   - Для `http`: `container_memory_mb = ceilTo64(($maxConcurrentProcesses * $phpMemoryMb) + 256)`.
     - При `max_concurrent_processes = 2`, `php_memory_mb = 128` → `512M` (12 сервисов, включая `admin-http` и `student-http`).
     - При `max_concurrent_processes = 4`, `php_memory_mb = 128` → `768M` (`school-http`, `content-http`).
   - Для `worker` и `scheduler`: `php_memory_mb = 256` (из `resource-budgets.json` или fallback `256`), `container_memory_mb = ceilTo64($phpMemoryMb + 256)` → `512M`.
3. В цикле рендеринга ролей (`tools/bin/compose-prod:116-128`):
   - **Убрать ограничение `&& $manifest['kind'] === 'owner'`** на строке `119`: теперь **все 14 `*-http`** (12 owners + `admin` + `student`) обязаны иметь запись `process === 'http'` в `resource-budgets.json` (fail-closed `fail("compose-prod: missing HTTP process allocation for {$id}")`, если отсутствует).
   - Для каждой роли `http` добавить в `environment`:
     - `PHP_FPM_PM_MAX_CHILDREN: '<limit>'`
     - `PHP_MEMORY_LIMIT: '<php_memory_mb>M'` (например `'128M'`)
   - Если рассчитанный `container_memory_mb` отличается от базового `512M` из `x-application` (например `768M` для `school-http` и `content-http`), вывести в определении роли явный override `deploy.resources.limits` (сохраняя `cpus: "1"` и задавая `memory: '<computed>M'`).
   - Для ролей `worker` и `scheduler` добавить в `environment`: `PHP_MEMORY_LIMIT: '256M'` (согласовано с `--memory=256` в `queue:work`).
4. В `x-runtime-env` (`tools/bin/compose-prod:62-74`) добавить:
   - `TRUSTED_PROXY: ${TRUSTED_PROXY:-local}`
5. В CLI-аргументах `tools/bin/compose-prod:16-30` разрешить передачу опционального целевого пути и для `--write` (`--write [<compose-file>] [--files]`, аналогично `--check [<compose-file>] [--files]`), чтобы `compose-prod-hardening.sh` мог тестировать рендер во временный файл без касания tracked `GEN`-файлов в source-волне.

### Шаг 2. Документирование `TRUSTED_PROXY` в `docker/production.env.example`
Добавить в `docker/production.env.example` задокументированную настройку:
```dotenv
# Trust X-Forwarded-* headers only from private/loopback reverse proxy networks ('local'), never wildcard '*'.
TRUSTED_PROXY=local
```
Не удалять существующие переменные (`EDUFY_SECRET_MODE`, `SESSION_SECURE_COOKIE`, `REDIS_MAXMEMORY` из `T21` и пр.).

### Шаг 3. Безопасный `docker/php/php.ini`, `docker/php/warm-opcache.php` и `docker/app.Dockerfile`
1. В `docker/php/php.ini`:
   - Заменить строку `6` `memory_limit = 1G` на `memory_limit = 256M` (убедиться, что в файле полностью отсутствует `1G`).
   - Сохранить `upload_max_filesize = 200M`, `post_max_size = 200M`, `max_execution_time = 300`, `max_input_time = 300`, `max_file_uploads = 20`.
   - Добавить блок production OPcache (`S10` §3.5):
     ```ini
     opcache.enable = 1
     opcache.validate_timestamps = 0
     opcache.file_cache = /var/cache/php-opcache
     opcache.file_cache_read_only = 1
     opcache.memory_consumption = 128
     opcache.interned_strings_buffer = 16
     opcache.max_accelerated_files = 20000
     ```
2. Создать `docker/php/warm-opcache.php` строго по спецификации `S10` §3.5:
   - Читает `/var/www/html/vendor/composer/autoload_classmap.php` (опциональный `$argv[1]` для юнит/CLI-тестирования), проверяет `function_exists('opcache_compile_file')`, компилирует уникальные `.php`-файлы, печатает `warm-opcache: compiled=<N> skipped=<M>`, и падает с `exit(1)` если `$compiled === 0`.
3. В `docker/app.Dockerfile` (в стадии `runtime`, до `USER www-data`, с сохранением всех изменений из `T13`/`T23`):
   - Скопировать `docker/php/php.ini` в runtime PHP conf.d (если не копируется из базового образа — убедиться, что `docker/php/php.ini` применяется в `runtime` стадии, например `COPY --chmod=644 docker/php/php.ini /usr/local/etc/php/conf.d/99-edufy.ini`), затем выполнить прогрев:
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
   - Примечание: staging `docker/php/` в build context `tools/bin/image` уже добавлен в `T13`.

### Шаг 4. `TRUSTED_PROXY=local` в `packages/runtime/src/Service.php`
Заменить пустой колбэк `->withMiddleware(static function (Middleware $middleware): void {})` в `packages/runtime/src/Service.php:32` на реализацию из `S10` §3.3:
- Читает `getenv('TRUSTED_PROXY')`; если не задано или пусто — ничего не включает.
- `match (strtolower(trim($trusted)))`:
  - `'local'` → `['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1', 'fc00::/7']`
  - `'none', 'off', 'false'` → `null`
  - `default` → CSV-список непустых CIDR/IP (без молчаливого превращения в `'*'`).
- Вызывает `$middleware->trustProxies(at: $proxies, headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO)`.
- Выделить чистый публичный helper-метод `Service::parseTrustedProxies(string|false $raw): ?array` (или тестировать через полный `Service::configure(...)->create()` + `HttpKernel::handle()`), чтобы гарантировать проверяемость в `RuntimePolicyTest.php`.

### Шаг 5. `cache.serializable_classes = false` и `Schedule::alwaysOnOneServer()` в `packages/runtime/src/RuntimeServiceProvider.php`
1. В `RuntimeServiceProvider::register()` (`L79-91`), сразу после настройки `self::DEFAULTS`:
   ```php
   if ($config->get('cache.serializable_classes') === null) {
       $config->set('cache.serializable_classes', false);
   }
   ```
   Не перетирать, если конкретное приложение явно задало строгий allowlist классов в конфиге.
2. В `RuntimeServiceProvider::boot()` (`L145-184`):
   - Проверить наличие `\Illuminate\Console\Scheduling\Schedule::alwaysOnOneServer()` в установленном `illuminate/console`:
     - Если метод существует (`method_exists(Schedule::class, 'alwaysOnOneServer')`), вызвать `Schedule::alwaysOnOneServer()`.
     - Если метод отсутствует в установленной минорной версии Laravel, применить `$this->app->afterResolving(Schedule::class, ...)` / перебор `$schedule->events()` перед запуском, чтобы каждая задача получала `$event->onOneServer()`.
   - Убедиться, что существующие хуки (`JobProcessing`, `Looping`, `CommandFinished`, `CorrelationId`, `WireDeadline`, `TenantSqlGuard`) не нарушены.

### Шаг 6. Обновление `packages/runtime/tests/RuntimeTest.php` и создание `packages/runtime/tests/RuntimePolicyTest.php`
1. В `RuntimeTest.php`:
   - Добавить `TRUSTED_PROXY` в `tearDown()` очистку `putenv()` (`L76`), чтобы тесты были полностью изолированы.
   - Сохранить все существующие тесты без ослабления.
2. Создать `packages/runtime/tests/RuntimePolicyTest.php`, покрывающий:
   - **`cache.serializable_classes`:** после бута `RuntimeServiceProvider` значение `config('cache.serializable_classes') === false`; скаляры/массивы сохраняются и читаются из кэша; сериализованный объект произвольного класса при `unserialize(..., ['allowed_classes' => config('cache.serializable_classes')])` превращается в `__PHP_Incomplete_Class` и **не** вызывает `__wakeup()`/`__destruct()` гаджет; явный пользовательский allowlist в конфиге не затирается.
   - **`TRUSTED_PROXY=local`:**
     - запрос с приватного IP (`REMOTE_ADDR=172.18.0.5` или `127.0.0.1`) с `X-Forwarded-Proto: https` и `X-Forwarded-For: 203.0.113.10` → `$request->isSecure() === true`, `$request->ip() === '203.0.113.10'`;
     - **негативный тест:** запрос с публичного внешнего IP (`REMOTE_ADDR=198.51.100.42`) с поддельными `X-Forwarded-Proto: https` и `X-Forwarded-For: 10.0.0.1` → `$request->isSecure() === false`, `$request->ip() === '198.51.100.42'`;
     - `TRUSTED_PROXY=none` отключает доверие даже для `127.0.0.1`.
   - **`Schedule::alwaysOnOneServer()`:** задача, зарегистрированная через `$schedule->command('runtime:metrics')->everyMinute()`, имеет `$event->onOneServer === true` без ручного вызова `->onOneServer()`.

### Шаг 7. Обновление `tools/tests/compose-prod-hardening.sh`
1. Добавить `TRUSTED_PROXY` в список `unset` в строке `10`.
2. Добавить поддержку опционального режима `EDUFY_COMPOSE_RENDER_TMP=1` (для прогона в source-волне `T34` до барьера `T41`):
   - По умолчанию (`EDUFY_COMPOSE_RENDER_TMP` не задан — используется в `T41` и CI): выполняется строгий `$php_bin tools/bin/compose-prod --check` и `--check --files`, и проверяются реальные `compose.prod.yaml` / `compose.prod.files.yaml` (нулевое ослабление!).
   - При `EDUFY_COMPOSE_RENDER_TMP=1`: скрипт рендерит во временные `$tmp/compose.prod.yaml` и `$tmp/compose.prod.files.yaml` через `compose-prod --write "$tmp/compose.prod.yaml"` и `compose-prod --write "$tmp/compose.prod.files.yaml" --files`, и прогоняет **весь** набор проверок против этих временных файлов.
3. Обновить проверки в PHP-блоке `compose-prod-hardening.sh`:
   - Все **14** `*-http` (включая `admin-http` и `student-http`, убрать условие `if ($manifest['kind'] === 'owner')` на `L224`) обязаны иметь `PHP_FPM_PM_MAX_CHILDREN === (string) $httpLimits[$id]` и `PHP_MEMORY_LIMIT === $phpMem.'M'`.
   - Проверка `deploy.resources.limits.memory` (`L219`): проверять точный расчёт по формуле (`768M` / `805306368` для `school-http` и `content-http`; `512M` / `536870912` для остальных `http`, `worker` и `scheduler`).
   - Проверка `PHP_MEMORY_LIMIT === '256M'` для всех `worker` и `scheduler`.
   - Проверка `TRUSTED_PROXY === 'local'` во всех ролях.
   - Проверка `docker/php/php.ini`: `memory_limit` равен `256M` (и НЕ `1G`), `opcache.file_cache_read_only = 1`, `opcache.file_cache = /var/cache/php-opcache`, `opcache.validate_timestamps = 0`.
   - Проверка `docker/app.Dockerfile`: наличие `warm-opcache.php` и `chmod -R a=rX /var/cache/php-opcache`.

### Шаг 8. Зафиксировать `canonical_metadata_deltas` в `plan/core-ench/evidence/T34.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "compose_prod_regenerate",
  "reason": "tools/bin/compose-prod updated with BFF PHP_FPM_PM_MAX_CHILDREN, 768M memory limit for school-http/content-http, PHP_MEMORY_LIMIT, and TRUSTED_PROXY=local",
  "commands": [
    "php tools/bin/compose-prod --write",
    "php tools/bin/compose-prod --write --files",
    "bash tools/tests/compose-prod-hardening.sh"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - Все существующие тесты в `packages/runtime/tests/RuntimeTest.php`, `FileSecretsTest.php`, `ReadinessTest.php`.
  - Все проверки безопасности в `tools/tests/compose-prod-hardening.sh` (`read_only: true`, `cap_drop: [ALL]`, `no-new-privileges:true`, `volume.nocopy: true` из `T13`, dir-mount secrets и Redis AOF `noeviction` из `T21`, `SIGQUIT` для `http` / `SIGTERM` для `worker` и `scheduler`).
- **Намеренно обновляются:**
  - `tools/tests/compose-prod-hardening.sh:219,224-226`: `PHP_FPM_PM_MAX_CHILDREN` теперь проверяется для всех 14 `*-http` (включая BFF), а `limits.memory` — `768M` для `school-http`/`content-http` и `512M` для остальных ролей; добавляются проверки `PHP_MEMORY_LIMIT`, `TRUSTED_PROXY=local`, `php.ini` и `warm-opcache.php`.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T34` и выполнить:

```bash
# 1. Тесты пакета runtime (включая новый RuntimePolicyTest)
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit' 2>&1 | tee storage/hybrid/modernization/T34/runtime-package.log

# 2. Проверка compose-prod hardening в pre-barrier режиме (без касания GEN-файлов)
EDUFY_COMPOSE_RENDER_TMP=1 bash tools/tests/compose-prod-hardening.sh 2>&1 | tee storage/hybrid/modernization/T34/compose-prod-hardening.log

# 3. Синтаксическая проверка warm-opcache.php и php.ini
php -l docker/php/warm-opcache.php 2>&1 | tee storage/hybrid/modernization/T34/warm-opcache-lint.log
php -r '$ini = parse_ini_file("docker/php/php.ini"); assert(($ini["memory_limit"] ?? "") === "256M"); assert((string) ($ini["opcache.file_cache_read_only"] ?? "") === "1"); echo "php.ini OK\n";' 2>&1 | tee storage/hybrid/modernization/T34/php-ini-check.log

# 4. Проверка соблюдения write_scope и валидности квитанции
php tools/bin/plan-check --verify-diff T34 2>&1 | tee storage/hybrid/modernization/T34/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T34 2>&1 | tee storage/hybrid/modernization/T34/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- `RuntimePolicyTest` проходит 100% проверок (`0 skipped`, `0 failures`), включая негативный тест `TRUSTED_PROXY=local` с публичного IP и `__PHP_Incomplete_Class` для кэша.
- `compose-prod-hardening.sh` подтверждает все 14 `*-http` (`school-http` и `content-http` = `768M`, `admin-http` и `student-http` имеют `PHP_FPM_PM_MAX_CHILDREN`), `worker`/`scheduler` = `PHP_MEMORY_LIMIT=256M`, `TRUSTED_PROXY=local`.
- `compose.prod.yaml` и `compose.prod.files.yaml` **не изменены** в `git status`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Все сервисы сохраняют прежние имена ролей, порты, healthchecks и переменные окружения.
  - `TRUSTED_PROXY` конфигурируется через env (по умолчанию `local`; может быть задан явным CIDR-списком или `none`).
  - `cache.serializable_classes` применяется только если приложение не задало свой явный allowlist.
  - Прогретый OPcache (`/var/cache/php-opcache`, `chmod a=rX`) полностью совместим с `read_only: true` и ускоряет холодный старт.
- **Безопасный откат:**
  - До барьера `T41` — простой `git checkout` файлов из `write_scope` `T34` и удаление 2 созданных файлов.
  - После выкладки — возврат на предыдущий `RELEASE_BUNDLE` и переключение `TRUSTED_PROXY` / `memory_limit` через новый admitted digest без каких-либо миграций БД.

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T34.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] BFF (`admin-http`, `student-http`) получают `PHP_FPM_PM_MAX_CHILDREN` из `architecture/manifests/resource-budgets.json` (условие `$manifest['kind'] === 'owner'` удалено).
- [ ] `school-http` и `content-http` (`4 × 128M`) получили `deploy.resources.limits.memory: 768M` (НЕ `512M`!), а остальные `http`/`worker`/`scheduler` — `512M` с согласованным `PHP_MEMORY_LIMIT` (`128M` / `256M`).
- [ ] `docker/php/php.ini` больше не содержит `memory_limit = 1G` (`memory_limit = 256M` и `opcache.file_cache_read_only = 1`).
- [ ] `docker/app.Dockerfile` прогревает `/var/cache/php-opcache` через `docker/php/warm-opcache.php` и переводит каталог в read-only (`chmod -R a=rX`).
- [ ] `cache.serializable_classes = false` выставлен в `RuntimeServiceProvider::register()` и проверен тестом на `__PHP_Incomplete_Class`.
- [ ] `TRUSTED_PROXY=local` в `Service.php` доверяет только RFC1918/loopback/ULA-сетям и **не** доверяет заголовкам `X-Forwarded-*` с публичных IP (доказано негативным тестом в `RuntimePolicyTest.php`).
- [ ] `Schedule::alwaysOnOneServer()` (или эквивалентный hook на `Schedule`) гарантирует `$event->onOneServer === true` по умолчанию.
- [ ] `GEN`-файлы `compose.prod.yaml` и `compose.prod.files.yaml` **не изменены** в `T34`; дельта записана в `canonical_metadata_deltas` для `T41`, а дефолтный `compose-prod-hardening.sh` (без `EDUFY_COMPOSE_RENDER_TMP=1`) по-прежнему fail-closed на stale Compose.

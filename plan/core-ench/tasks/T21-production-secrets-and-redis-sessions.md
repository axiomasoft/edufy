---
id: T21
slug: production-secrets-and-redis-sessions
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S10, S11]
audits: [OPS, NEW]
evidence: plan/core-ench/evidence/T21.json
log_dir: storage/hybrid/modernization/T21
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T21: Dir-mount секретов (согласованный `FileSecrets` + inode check), Student Redis sessions и Redis 7 Multi-Part AOF

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` production-стек содержит четыре связанных дефекта безопасности секретов и устойчивости сессий:

1. **Одиночные file-level `secrets:` ломают ротацию секретов (stale inode):**
   - `tools/bin/compose-prod:169-183,203-209` монтирует в `compose.prod.files.yaml` одиночные файлы (`app_key`, `db_password`, `wire.json`) через top-level `secrets:`.
   - При атомарной ротации на хосте (`write tmp -> rename -> APP_KEY`) хост получает новый inode, тогда как работающий контейнер продолжает видеть старый удалённый inode до пересоздания.
   - Кроме того, имена файлов на хосте в `tools/bin/lib/production-secrets.php:8-70` (`APP_KEY`, `DB_PASSWORD`, `wire.json`) расходятся по регистру с именами, которые читает `packages/runtime/src/FileSecrets.php:20,26` (`/run/secrets/app_key`, `/run/secrets/db_password`).
2. **Отсутствие контроля дрейфа inode и типа монтирования секретов в `prod-doctor`:**
   - `docker/Makefile:291-328` не проверяет, что в режиме `EDUFY_SECRET_MODE=files` смонтирован именно read-only каталог `/run/secrets/<service>:ro` без утечки корня или `release/` и с совпадающими inode хоста и контейнера.
3. **Хардкод `session.driver => 'file'` и `session.secure => true` в Student BFF:**
   - `apps/student/src/StudentServiceProvider.php:19-21` перезаписывает `SESSION_DRIVER` жёстким `config(['session.driver' => 'file'])` во всех не-testing окружениях, а `tools/bin/compose-prod:227-232` задаёт `SESSION_DRIVER: file` + `SESSION_FILES: /var/www/html/storage/framework/sessions`. При `tmpfs /var/www/html/storage/framework` любой рестарт `student-http` уничтожает все активные сессии студентов и блокирует горизонтальное масштабирование (`> 1` реплики).
   - `apps/student/src/StudentServiceProvider.php:16` жёстко задаёт `'session.secure' => true`, игнорируя единую политику `SESSION_SECURE_COOKIE` (`true`/`false`/`null`).
4. **Redis 7 без AOF и без `--maxmemory-policy noeviction`:**
   - `tools/bin/compose-prod:148-158` запускает `redis:7-alpine` без `--appendonly yes`, без `--appendfsync everysec`, без `--maxmemory` и без `--maxmemory-policy noeviction`. Рестарт Redis теряет сессии `admin` и `student`, а отсутствие `noeviction` при переполнении памяти создаёт риск вытеснения активных сессий и распределённых мьютексов планировщика.

**Цель задачи:** перевести `compose.prod.files.yaml` (через генератор `tools/bin/compose-prod`) на read-only dir-mount `/run/secrets/<service>:ro` с `create_host_path: false`, согласовать `FileSecrets.php` и `production-secrets.php`, добавить inode-check `tools/bin/lib/secret-mount-check.php` в `prod-doctor`, перевести `student` BFF на `SESSION_DRIVER=redis` и включить на Redis 7 Multi-Part AOF + `--maxmemory-policy noeviction`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Задача `T05` (Wave 1), `T13` (Wave 3) и барьер `T17` завершены со статусом `"done"` (`volume.nocopy: true`, `init-storage.php`, `SIGQUIT`/`SIGTERM` уже применены в `tools/bin/compose-prod` и `docker/Makefile`).

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §5.
2. `plan/core-ench/specs/S10-production-lifecycle.md` — Часть II (`§2.1`–`§2.4`: dir-mount секретов, права каталогов для `uid 33`, выравнивание `FileSecrets.php`, `secret-mount-check.php` и `prod-doctor`), чеклист ловушек для `T21`.
3. `plan/core-ench/specs/S11-student-and-session-security.md` — Часть III (`§3.1`–`§3.3`: удаление хардкода `session.driver => 'file'`, `SESSION_SECURE_COOKIE`, `compose-prod` для `student` и `redis`, обоснование `--maxmemory-policy noeviction`, тесты), чеклист ловушек для `T21`.
4. `plan/core-ench/decisions.md` — решение `D09` (dir-mount секретов, Student Redis sessions, Redis 7 AOF `noeviction`).
5. Обязательный файл `read_scope`:
   - `tools/bin/secrets`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `tools/bin/compose-prod`
- `docker/Makefile`
- `tools/bin/lib/production-secrets.php`
- `packages/runtime/src/FileSecrets.php`
- `packages/runtime/tests/FileSecretsTest.php`
- `apps/student/src/StudentServiceProvider.php`
- `apps/student/tests/Component/StudentSessionContinuationTest.php`
- `tools/tests/production-secrets.sh`
- `tools/tests/compose-session-cookie.sh`
- `tools/tests/compose-prod-hardening.sh`
- `docker/production.env.example`

### Разрешено создавать (`create`)
- `tools/bin/lib/secret-mount-check.php`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T21.json`

### Только для чтения (`read_scope`)
- `tools/bin/secrets`

### Не трогать / Out-of-Scope
- **НЕ изменять** `compose.prod.yaml` и `compose.prod.files.yaml` напрямую в `T21`: оба файла входят в `plan/core-ench/inventory/generated-files.json` и перегенерируются на барьере `T25` командами `php tools/bin/compose-prod --write` и `php tools/bin/compose-prod --write --files`! (Для тестов `compose-prod-hardening.sh` и `production-secrets.sh` в `T21` генератор вызывается на временные файлы или `--stdout` / temp dir, не перезаписывая tracked `compose.prod.yaml` / `compose.prod.files.yaml` в рабочем дереве!)
- **НЕ изменять** `packages/runtime/src/RuntimeServiceProvider.php` и `packages/runtime/src/Service.php` (`RuntimeServiceProvider` занят `T20` в этой же Wave 5; `cache.serializable_classes` и `TRUSTED_PROXY` относятся к `T34`).
- **НЕ изменять** FPM/memory лимиты `PHP_FPM_PM_MAX_CHILDREN` для BFF и `768M` для `school-http`/`content-http` в `tools/bin/compose-prod` (относятся к `T34`).
- **НЕ изменять** `docker/app.Dockerfile` (занят `T23` в этой же Wave 5!).
- **НЕ изменять** `apps/student/config/student.php` и `apps/student/app/Workspace/AssistedProcessController.php` (зона `T05`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Перевести `tools/bin/compose-prod` на dir-mount секретов, Student Redis sessions и Redis 7 AOF `noeviction`
В `tools/bin/compose-prod`:
1. **Режим `--files` (dir-mount вместо top-level `secrets:`):**
   - В `renderProductionCell()` при `$files === true` убрать секцию `secrets:` и добавить в `volumes:` каждого из 14 сервисов `<id>` (после `<id>_storage` с `volume.nocopy: true` из `T13`):
     ```yaml
       - type: bind
         source: ${EDUFY_SECRETS_DIR:?Set EDUFY_SECRETS_DIR}/<id>
         target: /run/secrets/<id>
         read_only: true
         bind:
           create_host_path: false
     ```
   - В `environment:` каждого из 14 сервисов при `$files === true` добавить:
     ```yaml
       EDUFY_RUNTIME_SECRET_FILES: '1'
       EDUFY_RUNTIME_SECRETS_DIR: /run/secrets/<id>
     ```
   - Для сервиса `pgsql` при `$files === true` убрать секцию `secrets:`, добавить bind-mount `${EDUFY_SECRETS_DIR:?Set EDUFY_SECRETS_DIR}/pgsql` → `/run/secrets/pgsql` (`read_only: true`, `bind.create_host_path: false`) и выставить `POSTGRES_PASSWORD_FILE: /run/secrets/pgsql/POSTGRES_PASSWORD`.
   - Удалить генерацию top-level секции `secrets:` при `$files === true` целиком.
2. **Student BFF (`renderProductionCell()`, ветка `elseif ($id === 'student')` `L227-232`):**
   - Заменить `SESSION_DRIVER: file` и удалить `SESSION_FILES: /var/www/html/storage/framework/sessions`:
     ```php
     } elseif ($id === 'student') {
         array_push($lines,
             '    CACHE_STORE: '.productionEnv('STUDENT_CACHE_STORE', 'redis'),
             '    SESSION_DRIVER: '.productionEnv('STUDENT_SESSION_DRIVER', 'redis'),
         );
     }
     ```
3. **Redis 7 durability и memory policy (`L148-158`):**
   - Добавить `command:` к сервису `redis`:
     ```yaml
       command:
         - redis-server
         - --appendonly
         - "yes"
         - --appendfsync
         - everysec
         - --maxmemory
         - ${REDIS_MAXMEMORY:-512mb}
         - --maxmemory-policy
         - noeviction
     ```
4. В `docker/production.env.example` задокументировать `REDIS_MAXMEMORY=512mb` и `STUDENT_SESSION_DRIVER=redis` (сохранив существующие переменные).

### Шаг 2. Исправить права каталогов секретов в `tools/bin/lib/production-secrets.php`
Проверить и зафиксировать права так, чтобы контейнер под `uid 33 (www-data)` гарантированно мог читать `/run/secrets/<service>/APP_KEY`, `DB_PASSWORD`, `wire.json` через dir-mount (без `EACCES`!), но при этом корень и `release/` оставались изолированы:
1. Канонические имена файлов в `${EDUFY_SECRETS_DIR}/<service>/`: `APP_KEY`, `DB_PASSWORD` (только для owner-сервисов), `wire.json`; в `${EDUFY_SECRETS_DIR}/pgsql/`: `POSTGRES_PASSWORD`.
2. Права:
   - Корень `${EDUFY_SECRETS_DIR}`: `0700` (или `0711`, проверить на живом `docker run --user 33:33` в `tools/tests/production-secrets.sh`!).
   - Подкаталоги `${EDUFY_SECRETS_DIR}/<service>` и `pgsql`: права без `world-writable` и без symlinks, допускающие traverse/read для `uid 33` внутри bind-mount (например `0555` или `0755` внутри приватного корня, либо `0750` с группой `33`, файлы `0444` — ни один сервис не видит чужие подкаталоги, так как смонтирован только его собственный подкаталог!).
   - Подкаталог `${EDUFY_SECRETS_DIR}/release`: строго `0700`, файлы `0400`/`0600` (никогда не монтируется ни в один контейнер).
3. Атомарная запись при генерации/ротации (`write tmp -> chmod -> rename`) сохранена для всех файлов секретов.

### Шаг 3. Согласовать `packages/runtime/src/FileSecrets.php` и `packages/runtime/tests/FileSecretsTest.php`
1. Обновить сигнатуру `FileSecrets::load(?string $directory = null): void`:
   - Приоритет выбора каталога:
     1) явный непустой `$directory`;
     2) env `EDUFY_RUNTIME_SECRETS_DIR` (если задан и непуст);
     3) fallback `'/run/secrets'`.
   - Реализовать резолвер `resolveSecretFile(string $dir, string $canonicalName, string $legacyName): string`:
     - проверяет наличие `$dir . '/' . $canonicalName` (`APP_KEY` / `DB_PASSWORD`) и `$dir . '/' . $legacyName` (`app_key` / `db_password`);
     - если существуют **оба** файла, сравнить их trimmed содержимое: если содержимое различается → `throw new RuntimeException("Ambiguous duplicate secret file: {$canonicalName}/{$legacyName}.")` (fail-closed!); если совпадает — использовать канонический;
     - если существует только канонический → читать его;
     - если существует только legacy → читать его (обратная совместимость N-1);
     - если не существует ни один → бросить `RuntimeException('Missing or invalid mounted secret: ' . $canonicalName)`.
   - `wire.json` читать из `$dir . '/wire.json'`.
   - Сохранить все проверки формата (`base64:` + 32 байта для `APP_KEY`, отсутствие `\r\n` в `DB_PASSWORD`, allowlist `EDUFY_WIRE_CREDENTIAL_NAMES`, отсутствие `\0`).
2. Расширить `packages/runtime/tests/FileSecretsTest.php`:
   - Покрыть dir-mount с uppercase-именами (`APP_KEY`, `DB_PASSWORD`, `wire.json`) и `EDUFY_RUNTIME_SECRETS_DIR`.
   - Покрыть legacy lowercase fallback (`app_key`, `db_password`).
   - Покрыть fail-closed исключение при одновременном наличии `APP_KEY` и `app_key` с разным содержимым.
   - Покрыть BFF-режим без `DB_CONNECTION=pgsql` (не требует `DB_PASSWORD`).

### Шаг 4. Создать `tools/bin/lib/secret-mount-check.php` и подключить в `docker/Makefile` (`prod-doctor`)
1. Создать автономный CLI-скрипт `tools/bin/lib/secret-mount-check.php`:
   - Поддерживает два режима проверки:
     - `--compose-json=<path>` (статическая валидация `compose config --format json` на отсутствие file-mount и top-level `secrets:`, наличие bind-mount `/run/secrets/<service>:ro` + `create_host_path: false` и изоляцию каталогов);
     - `--container=<name> --service=<id> --secrets-dir=<host_dir> [--kind=owner|bff|pgsql]` (live-проверка запущенного контейнера через `docker inspect` + `docker exec`).
   - В live-режиме проверяет:
     1. В `.Mounts` присутствует ровно один secret bind-mount: `Type === 'bind'`, `Destination === '/run/secrets/' . $service`, `RW === false`, `Source` совпадает с `realpath($hostDir . '/' . $service)`.
     2. Отсутствуют любые одиночные file-mount к `APP_KEY`/`DB_PASSWORD`/`wire.json`/`POSTGRES_PASSWORD` и отсутствуют монтирования корня `$hostDir` или `$hostDir/release`.
     3. Для каждого ожидаемого файла (`APP_KEY`, `wire.json`, `DB_PASSWORD` для owner; `POSTGRES_PASSWORD` для `pgsql`): сравнивает host inode (`stat()['ino']` и sha256 файла на хосте) с container inode (`docker exec <container> php -r 'echo fileinode($argv[1]);'` или `stat -c '%i'` для `pgsql`).
     4. **НИКОГДА не печатает значения секретов в stdout/stderr!** При расхождении inode или `RW === true` печатает `FAIL: <service> secret mount drift (<file>)` и выходит с кодом `1`.
2. В `docker/Makefile` в цели `prod-doctor` (`L291-328`):
   - Когда `EDUFY_SECRET_MODE=files`, вызывать `$(PROD_PHP) tools/bin/lib/secret-mount-check.php` для каждого проверяемого контейнера (`owner`, `bff`, `pgsql`) и падать, если проверка вернула ненулевой код.

### Шаг 5. Обновить `apps/student/src/StudentServiceProvider.php` и `StudentSessionContinuationTest.php`
1. В `apps/student/src/StudentServiceProvider.php`:
   - **Полностью удалить** блок `if (! $this->app->environment('testing')) { config(['session.driver' => 'file']); }` (`L19-21`).
   - Согласовать `'session.secure'` с `Env::get('SESSION_SECURE_COOKIE', true)` строго по `S11` §3.1 (`true|'true'|'1'|1 => true`, `false|'false'|'0'|0 => false`, `null|'null'|'' => null`, `default => true`).
   - Сохранить `EncryptCookies::except(['identity_session'])`, `'session.cookie' => 'student_session'`, `'session.http_only' => true`, `'session.same_site' => 'lax'`, `'session.encrypt' => true`.
2. В `apps/student/tests/Component/StudentSessionContinuationTest.php`:
   - Добавить тесты:
     - `StudentServiceProvider` при `APP_ENV=production` и `SESSION_DRIVER=redis` **не** перезаписывает `session.driver` на `'file'`.
     - `StudentServiceProvider` корректно отражает `SESSION_SECURE_COOKIE` для `true`, `false`, `null`.

### Шаг 6. Обновить тесты `production-secrets.sh`, `compose-session-cookie.sh`, `compose-prod-hardening.sh`
> **Критично для `write_scope` `T21`:** поскольку `compose.prod.yaml` и `compose.prod.files.yaml` принадлежат барьеру `T25`, тесты должны уметь проверять вывод `php tools/bin/compose-prod` во временный файл (если в дереве лежат ещё pre-T25 `compose.prod*.yaml`, либо использовать `--output` / временный рендер в тестах, но убедиться, что и после `T25` тесты на реальных `compose.prod*.yaml` проходят!). Проверить, как `compose-prod-hardening.sh` и `production-secrets.sh` рендерят конфиги сейчас, и не мутировать tracked `compose.prod*.yaml` во время прогона!

1. `tools/tests/compose-prod-hardening.sh`:
   - Добавить `STUDENT_SESSION_DRIVER` и `REDIS_MAXMEMORY` в `unset`.
   - Проверять для `student-http`: `SESSION_DRIVER === 'redis'`, `CACHE_STORE === 'redis'`, отсутствие `SESSION_FILES`.
   - Проверять для `redis`: наличие в `command` флагов `--appendonly`, `yes`, `--appendfsync`, `everysec`, `--maxmemory`, `--maxmemory-policy`, `noeviction`.
   - Для `--files` конфигурации проверять отсутствие top-level `secrets:`, наличие bind-mount `/run/secrets/<service>:ro` с `create_host_path: false` и `EDUFY_RUNTIME_SECRETS_DIR=/run/secrets/<service>`.
2. `tools/tests/production-secrets.sh`:
   - Проверить dir-mount с реальным `uid 33` (чтение `APP_KEY`/`DB_PASSWORD`/`wire.json` без `EACCES`), проверку `secret-mount-check.php`, обнаружение смены inode при атомарном `rename` на хосте (в dir-mount контейнер **сразу** видит новый inode без рестарта, а при искусственном file-mount `secret-mount-check.php` ловит drift!), и (при наличии Docker) переживание рестарта Redis с AOF (`CONFIG GET appendonly = yes`, `CONFIG GET maxmemory-policy = noeviction`).
3. `tools/tests/compose-session-cookie.sh`:
   - Расширить проверку, чтобы `StudentServiceProvider` согласованно декодировал `SESSION_SECURE_COOKIE` (`true`/`false`/`null`) без расхождения с `IdentityAudience`.

### Шаг 7. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T21.json` обязательно записать дельту для регенерации `compose.prod.yaml` и `compose.prod.files.yaml` на барьере `T25`:
```json
[
  {
    "target_barrier": "T25",
    "kind": "compose_prod_regenerate",
    "reason": "tools/bin/compose-prod updated for dir-mount secrets (/run/secrets/<service>:ro), student SESSION_DRIVER=redis, and Redis 7 AOF + noeviction",
    "commands": [
      "php tools/bin/compose-prod --write",
      "php tools/bin/compose-prod --write --files"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - Все существующие проверки `apps/student/tests/Component/` (включая `SchoolProcessAssistedJourneyTest`, `ParentAssistedJourneyTest` из `T05`).
  - Все проверки `tools/tests/production-secrets.sh` по валидации `APP_KEY`, `DB_PASSWORD`, `wire.json` и изоляции `release/`.
- **Намеренно обновляются:**
  - `packages/runtime/tests/FileSecretsTest.php` — расширяется кейсами `APP_KEY`/`DB_PASSWORD` uppercase, `EDUFY_RUNTIME_SECRETS_DIR`, legacy fallback и конфликтующих дубликатов.
  - `apps/student/tests/Component/StudentSessionContinuationTest.php` — добавляется проверка отсутствия хардкода `file`-драйвера и соответствия `SESSION_SECURE_COOKIE`.
  - `tools/tests/compose-prod-hardening.sh`, `tools/tests/production-secrets.sh`, `tools/tests/compose-session-cookie.sh` — обновляются ожидания с `SESSION_DRIVER=file` на `redis`, с file-level `secrets:` на dir-mount `/run/secrets/<service>:ro` и на флаги Redis 7 AOF `noeviction`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T21

# 1. Секреты, dir-mount и inode-check
bash tools/tests/production-secrets.sh \
  2>&1 | tee storage/hybrid/modernization/T21/production-secrets.log

# 2. Политика cookie (включая StudentServiceProvider)
bash tools/tests/compose-session-cookie.sh \
  2>&1 | tee storage/hybrid/modernization/T21/compose-session-cookie.log

# 3. Закалка compose-prod (dir-mount, student redis, redis AOF + noeviction)
bash tools/tests/compose-prod-hardening.sh \
  2>&1 | tee storage/hybrid/modernization/T21/compose-prod-hardening.log

# 4. Component-тесты Student BFF
php tools/bin/test service student --suite component \
  2>&1 | tee storage/hybrid/modernization/T21/student-component.log

# 5. Unit-тесты FileSecrets
php apps/school/vendor/bin/phpunit packages/runtime/tests/FileSecretsTest.php \
  2>&1 | tee storage/hybrid/modernization/T21/file-secrets-unit.log

# 6. Валидация write_scope и квитанции
php tools/bin/plan-check --verify-diff T21 \
  2>&1 | tee storage/hybrid/modernization/T21/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T21 \
  2>&1 | tee storage/hybrid/modernization/T21/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`.
- `compose.prod.yaml` и `compose.prod.files.yaml` в рабочем дереве НЕ изменены до барьера `T25` (`plan-check --verify-diff T21` === `0`).
- В `production-secrets.log` подтверждены: чтение под `uid 33`, обновление видимого inode при атомарном `rename`, отказ `secret-mount-check.php` на file-mount / `RW=true` / inode drift, и отсутствие значений секретов в логах.

## 7. Совместимость и безопасный откат

- **Совместимость:**
  - `FileSecrets.php` поддерживает оба варианта имён (`APP_KEY`/`app_key`, `DB_PASSWORD`/`db_password`) и дефолт `/run/secrets` при отсутствии `EDUFY_RUNTIME_SECRETS_DIR`, обеспечивая плавный переход между старыми и новыми контейнерами.
  - Переключение `student-http` на Redis-сессии требует перезахода текущих активных браузерных сессий студентов при однократном переключении с `file` на `redis`, после чего все последующие рестарты/деплои и горизонтальные реплики сохраняют сессии.
- **Безопасный откат:**
  - Аварийный откат драйвера сессий `student` возможен через env `STUDENT_SESSION_DRIVER=file` (без правки кода).
  - Полный откат dir-mount — `git revert` коммита `T21` и регенерация `compose.prod*.yaml` на барьере.

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T21.json` заполнить `reviewer_traps_verified`:

1. **Отсутствие `EACCES` для `uid 33` при dir-mount:** контейнер под `uid 33 (www-data)` реально читает `/run/secrets/<service>/APP_KEY`, `DB_PASSWORD`, `wire.json` из read-only dir-mount, при этом не имеет доступа к другим сервисам и каталогу `release/`.
2. **`FileSecrets` fail-closed на конфликтующих дубликатах:** одновременное присутствие `APP_KEY` и `app_key` с разным содержимым бросает `RuntimeException`.
3. **Inode-check в `prod-doctor` без утечки секретов:** `tools/bin/lib/secret-mount-check.php` сверяет host vs container inode и `RW === false`, падает при file-mount / `RW=true` / inode drift, и никогда не выводит значения секретов.
4. **Удалён хардкод `session.driver => 'file'`:** в `apps/student/src/StudentServiceProvider.php` больше нет перезаписи `session.driver`, а `session.secure` согласован с `SESSION_SECURE_COOKIE`.
5. **Redis 7 Multi-Part AOF + `noeviction`:** команда `redis` содержит `--appendonly yes --appendfsync everysec --maxmemory ${REDIS_MAXMEMORY:-512mb} --maxmemory-policy noeviction` (никакого `allkeys-lru` / `volatile-lru`).
6. **`GEN`-изоляция соблюдена:** tracked `compose.prod.yaml` и `compose.prod.files.yaml` не изменены в `T21`, в `plan/core-ench/evidence/T21.json` записана `canonical_metadata_deltas` для `T25`.

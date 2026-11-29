---
id: T31
slug: scenario-development-contour
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S16]
audits: [DEV]
evidence: plan/core-ench/evidence/T31.json
log_dir: storage/hybrid/modernization/T31
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T31: Удалить legacy `svc-*`/root `app` из `compose.yaml`, добавить rootless Docker + Compose `>= 2.24.4` и сценарный `dev-contour`

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. Корневой `compose.yaml:1-717` содержит удалённый root monolith (`app`, `vite`, `queue`, `scheduler`), захардкоженные хостовые пути `/home/vostrikov/projects/packages/azguard` и `/home/vostrikov/projects/packages/chatom` (`compose.yaml:19-20`), закомментированные `reverb`/`docs` (`L676-708`), неиспользуемый volume `vite_node_modules` (`L717`), а также гигантский сгенерированный блок `# BEGIN generated service profiles ... # END generated service profiles` (`L143-633`) с профилями `svc-*`, который поддерживает `tools/bin/new-service:62,78-125` (`writeComposeProfiles()`).
2. `tools/bin/workspace-env:1-88` не умеет автоматически находить rootless Docker socket (`${XDG_RUNTIME_DIR:-/run/user/$(id -u)}/docker.sock`) при неработающем дефолтном сокете, и **не проверяет** минимальную версию `docker compose >= 2.24.4` до запуска контейнеров (критично для `bind.create_host_path: false` и `volume.nocopy: true`).
3. Отсутствует лёгкий сценарный dev-контур (`docker/compose.scenarios.yaml` + `tools/bin/dev-contour`), позволяющий локально поднять и верифицировать реальное межсервисное ребро (`enrollment`: `public-http -> school-http` + `school-worker` + disposable `scenario-pgsql` на `tmpfs` + K1 + E1 `integration.deliveries`) без подъёма всех 14 сервисов.

### Цель задачи
1. Очистить корневой `compose.yaml` до чистой локальной инфраструктуры (`pgsql` и `redis` с закреплёнными digest-образами, сеть `edufy_network`, volumes `pgsql_data` и `redis_data` — 0 `app`/`vite`/`queue`/`scheduler`/`svc-*` и 0 путей `/home/`).
2. Удалить `writeComposeProfiles()` из `tools/bin/new-service` и обновить `W10` (`tools/bin/new-service --check`, `tools/bin/workspace:100-115`, `tools/tests/new-service-check-readonly.php`, `tools/tests/workspace-negatives.sh`) так, чтобы `W10` запрещал возврат `app`/`vite`/`queue`/`scheduler`/`svc-*` и `/home/` в `compose.yaml`.
3. Добавить в `tools/bin/workspace-env` уважительный rootless Docker auto-detect (приоритет: явный `DOCKER_HOST` > не-default `docker context` > рабочий `docker info` > fallback на `${XDG_RUNTIME_DIR:-/run/user/$(id -u)}/docker.sock`) и строгую fail-closed проверку `docker compose >= 2.24.4` (`exit 2` до создания ресурсов).
4. Создать `docker/compose.scenarios.yaml`, CLI `tools/bin/dev-contour` (`list`, `up`, `verify`, `down` для сценария `enrollment` с обязательной уборкой в `trap`), тест `tools/tests/dev-contour.sh` и обновить `docker/Makefile` и `docker/README.md`.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая `T12` (стабильный `activation_operation_id` + digest в `Showcase`) и `T13` (`docker/Makefile` параллельный rollout / `init-storage.php`).

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5.
2. `plan/core-ench/specs/S16-dev-evidence-and-supply-chain.md` — §1 (`1.1` очистка `compose.yaml` и `new-service`, `1.2` `workspace-env` rootless auto-detect и `docker compose >= 2.24.4`, `1.3` `compose.scenarios.yaml` + `dev-contour`), §4 (чеклист ловушек ревьюера).
3. `plan/core-ench/decisions.md` — `D01`, `D07`.
4. Файлы `read_scope`:
   - `docker/compose.tools.yaml`
   - `docker/compose.suite-network.yaml`
5. Изменяемые файлы:
   - `compose.yaml` (`L1-35`, `L140-160`, `L630-717`)
   - `docker/Makefile`
   - `docker/README.md`
   - `tools/bin/new-service` (`L55-130`)
   - `tools/bin/workspace` (`L95-125`)
   - `tools/bin/workspace-env` (`L1-88`)
   - `tools/tests/new-service-check-readonly.php`
   - `tools/tests/workspace-negatives.sh`

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `compose.yaml`
- `docker/Makefile`
- `docker/README.md`
- `tools/bin/new-service`
- `tools/bin/workspace`
- `tools/bin/workspace-env`
- `tools/tests/new-service-check-readonly.php`
- `tools/tests/workspace-negatives.sh`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `docker/compose.scenarios.yaml`
- `tools/bin/dev-contour`
- `tools/tests/dev-contour.sh`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T31.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `docker/compose.tools.yaml`
- `docker/compose.suite-network.yaml`

### Не трогать / Out-of-Scope
- `compose.prod.yaml` и `compose.prod.files.yaml` (это `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`, управляемые `tools/bin/compose-prod`).
- `tools/bin/image`, `tools/bin/test`, `tools/bin/release-admit`, `tools/tests/release-acceptance.json` (принадлежат `T37` и `T38` в Wave 9).
- `docker/compose.tools.yaml` и `docker/compose.suite-network.yaml` (только чтение).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (регенерация выполняется в `T33`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Очистить корневой `compose.yaml`
Переписать `compose.yaml` так, чтобы в нём остались **исключительно**:
- Сервис `pgsql` с закреплённым образом `pgvector/pgvector:pg16@sha256:a36250871de0833b8757561c72f2477ef1ddd1101afa4e617fb552e0de514c6b`, портом `"127.0.0.1:${PGSQL_PORT:-5440}:5432"`, volume `pgsql_data:/var/lib/postgresql/data`, `./docker/postgres/init:/docker-entrypoint-initdb.d:ro`, healthcheck `pg_isready`, сетью `edufy_network`.
- Сервис `redis` с закреплённым образом `redis:7-alpine@sha256:6ab0b6e7381779332f97b8ca76193e45b0756f38d4c0dcda72dbb3c32061ab99`, портом `"127.0.0.1:${REDIS_PORT:-6385}:6379"`, volume `redis_data:/data`, healthcheck `redis-cli ping`, сетью `edufy_network`.
- `networks: { edufy_network: { driver: bridge } }`.
- `volumes: { pgsql_data: {}, redis_data: {} }`.
- **Полностью удалить:** `app`, `vite`, `queue`, `scheduler`, закомментированные `reverb`/`docs`, `vite_node_modules`, весь блок `# BEGIN generated service profiles ... # END generated service profiles` (`svc-*`), и любые упоминания `/home/vostrikov/`, `AZGUARD_PATH`, `CHATOM_PATH`.

### Шаг 2. Обновить `tools/bin/new-service`, `tools/bin/workspace` и тесты `W10`
1. В `tools/bin/new-service`:
   - Удалить вызов и функцию `writeComposeProfiles()` (`L62, L78-125`).
   - Вместо неё добавить read-only валидатор `checkComposeClean(): void`, вызываемый при `--check` (и проверяемый всегда без мутации `compose.yaml`):
     - Проверяет, что `compose.yaml` существует и **НЕ** содержит сервисов `app:`, `vite:`, `queue:`, `scheduler:`, `svc-`, маркеров `BEGIN generated service profiles`, или захардкоженных путей `#/(?:home|Users)/[A-Za-z0-9_.-]+/#`.
     - При обнаружении любого запрещённого паттерна добавляет запись в `$GLOBALS['newServiceCheck'][] = 'compose.yaml (forbidden legacy app/svc-* or host path)'` (при `--check`) или завершает с ошибкой.
2. В `tools/bin/workspace` (`L100-115`):
   - Убедиться, что `generatorDrift()` (правило `W10`) корректно транслирует ошибки `new-service --check` (включая нарушение чистоты `compose.yaml`).
3. Обновить `tools/tests/new-service-check-readonly.php` и `tools/tests/workspace-negatives.sh`:
   - Убрать ожидания генерации `svc-*` в `compose.yaml`.
   - Добавить негативный тест: если во временной копии `compose.yaml` вернуть `svc-school:` или `/home/user/packages`, `new-service --check` / `workspace check` (W10) падает с ненулевым exit code и упоминанием `W10` / `compose.yaml`.

### Шаг 3. Добавить rootless Docker auto-detect и `docker compose >= 2.24.4` в `tools/bin/workspace-env`
В `tools/bin/workspace-env` реализовать обе функции точно по `S16` §1.2:
1. `MIN_COMPOSE_VERSION = (2, 24, 4)`.
2. `detect_docker_env(env)`:
   - Если `env.get("DOCKER_HOST")` непустой → вернуть `env` без изменений.
   - Если `docker context show` успешен и возвращает непустое имя, отличное от `"default"` → вернуть `env` без изменений.
   - Если `docker info --format {{.ServerVersion}}` возвращает `0` → вернуть `env` без изменений.
   - Иначе проверить `Path(env.get("XDG_RUNTIME_DIR") or f"/run/user/{os.getuid()}") / "docker.sock"`: если `is_socket()`, вернуть копию `env` с `DOCKER_HOST=f"unix://{rootless_sock}"`.
3. `require_compose_version(env)`:
   - Выполнить `docker compose version --short`, убрать ведущий `v`, извлечь `^(\d+)\.(\d+)\.(\d+)`.
   - Если плагин отсутствует, вывод не парсится или `ver < (2, 24, 4)` → вывести явную ошибку в `stderr` и завершить с **`exit 2` ДО** запуска каких-либо `docker compose up/run/config` или создания сетей/томов!
4. В `main()`:
   - При `args == ["check"]` вызывать `env = detect_docker_env(env)`, затем `require_compose_version(env)`, затем существующие `docker info` и `docker compose ... config --quiet`.
   - При `args[0] == "run"`: вызывать `env = detect_docker_env(env)`; если запускаемая команда — `docker` с субкомандой `compose` (или в `env` не отключено), проверять `require_compose_version(env)` **до** `os.execvpe(...)` (чтобы любые `workspace-env run docker compose ...` также были защищены fail-closed!).

### Шаг 4. Создать `docker/compose.scenarios.yaml` и CLI `tools/bin/dev-contour`
1. Создать `docker/compose.scenarios.yaml` (только под профилем `enrollment`, с использованием закреплённых digest-образов, эфемерных портов строго на `127.0.0.1::8080` / `127.0.0.1::5432`, и `tmpfs` для `scenario-pgsql`):
   - `scenario-pgsql`: `pgvector/pgvector:pg16@sha256:a36250871de0833b8757561c72f2477ef1ddd1101afa4e617fb552e0de514c6b` на `tmpfs: [/var/lib/postgresql/data]`, healthcheck `pg_isready`.
   - `identity-fixture`: лёгкий PHP built-in server (на том же PHP 8.5 образе, что и `tools`) внутри сети сценария, отдающий валидные Wire HTTP ответы для `identity.principals.*` / `identity.consents.*` (честно отмечаемый в квитанции как `synthetic_edges: ["identity-fixture"]`).
   - `school-http`: реальный `apps/school` с `DB_USERNAME=school_runtime`, подключением к `scenario-pgsql`, подписанными Wire-ключами и `/ready` healthcheck.
   - `school-worker`: реальный воркер `apps/school` (очередь `school` + outbox relay), доставляющий событие `contingent.enrollment.activated` через `integration.deliveries` (E1).
   - `public-http`: реальный `apps/public` (`Showcase`) с `DB_USERNAME=public_portal_runtime`, реальным `PUBLIC_SCHOOL_URL=http://school-http:8080`, подписанными Wire-ключами к `school-http` и `/ready` healthcheck.
2. Создать исполняемый CLI `tools/bin/dev-contour` (`chmod +x`):
   - Подкоманды:
     - `tools/bin/dev-contour list` — выводит доступные сценарии (`enrollment` и краткое описание рёбер).
     - `tools/bin/dev-contour up <scenario> [--run-id=<id>] [--keep]` — вызывает `tools/bin/workspace-env` (rootless + Compose `>= 2.24.4`), поднимает проект `edufy-contour-<scenario>-<run_id>`, инициализирует `scenario-pgsql` через `tools/bin/db provision` + `db migrate public` + `db migrate school` + K1 + E1 и ждёт `/ready` на `school-http` и `public-http`.
     - `tools/bin/dev-contour verify <scenario> [--run-id=<id>] [--out=<receipt.json>] [--keep]`:
       1. Ставит `trap` для гарантированного `docker compose -p "$project" ... down -v --remove-orphans` при любом исходе (кроме `--keep`).
       2. Поднимает контур (если ещё не поднят) и проверяет `/ready` обоих сервисов.
       3. Сидит исходную заявку в `public_portal.pub_enrollment_requests` (и необходимые K1-справочники/школу), отправляет реальный HTTP-запрос активации на `public-http`, который по живому HTTP Wire вызывает `school-http` (`school.enrollment.activate`), создаёт зачисление в схеме `school` и через `school-worker` публикует событие в `integration.deliveries` (E1).
       4. Повторяет активацию с тем же `activation_operation_id` (`D07`) и проверяет: idempotent replay (`200`), ровно `1` зачисление в `school` и ровно `1` событие в `integration.deliveries`.
       5. При `--out=<receipt.json>` записывает JSON-квитанцию с полями: `schema_version`, `scenario: "enrollment"`, `status: "passed"`, `binding_mode: "mixed"`, `live_edges: ["public->school:school.enrollment.activate"]`, `synthetic_edges: ["identity-fixture"]`, `checks`.
     - `tools/bin/dev-contour down <scenario> [--run-id=<id>]` — полностью сносит проект (`down -v --remove-orphans`).

### Шаг 5. Обновить `docker/Makefile` и `docker/README.md`
1. В `docker/Makefile`:
   - Удалить битые/устаревшие цели, ссылающиеся на удалённые root `app`/`vite`/`svc-*` из `compose.yaml` (сохранив цели `compose-prod`, `init-storage` и параллельный rollout из `T13`/`T21`!).
   - Добавить удобные цели `contour-list`, `contour-up`, `contour-verify`, `contour-down` (делегирующие в `tools/bin/dev-contour`).
2. В `docker/README.md`:
   - Описать очищенный `compose.yaml` (только `pgsql` + `redis`), требования `docker compose >= 2.24.4`, rootless Docker auto-detect в `tools/bin/workspace-env` и запуск сценарного контура `tools/bin/dev-contour verify enrollment`.

### Шаг 6. Создать тест `tools/tests/dev-contour.sh`
Создать `tools/tests/dev-contour.sh` (`chmod +x`), проверяющий:
1. `compose.yaml` валиден через `docker compose -f compose.yaml config --quiet`, содержит только `pgsql` и `redis`, и `grep -E '(app:|vite:|queue:|scheduler:|svc-|/home/)' compose.yaml` возвращает `0` совпадений.
2. `docker/compose.scenarios.yaml` валиден через `docker compose -f docker/compose.scenarios.yaml --profile enrollment config --quiet`.
3. `tools/bin/workspace-env` негативные и позитивные юнит-проверки (с подменой `PATH` на stub `docker`):
   - при `docker compose version --short` = `2.20.0` завершается с exit code `2` до запуска контейнеров;
   - при `docker compose version --short` = `2.24.4` проходит проверку версии;
   - при явном `DOCKER_HOST=unix:///custom.sock` НЕ перетирает `DOCKER_HOST`;
   - при не-default `docker context show` НЕ перетирает контекст;
   - при падении `docker info` и наличии сокета в `$XDG_RUNTIME_DIR/docker.sock` выставляет `DOCKER_HOST=unix://$XDG_RUNTIME_DIR/docker.sock`.
4. `tools/bin/dev-contour list` выводит `enrollment`.
5. Запуск `tools/bin/dev-contour verify enrollment --out=storage/hybrid/modernization/T31/enrollment-receipt.json` (проверка живого ребра `public-http -> school-http` + K1 + E1 + idempotent replay + проверка, что после выхода не осталось контейнеров/сетей/томов проекта `edufy-contour-enrollment-*`!).

### Шаг 7. Записать `plan/core-ench/evidence/T31.json`
Собрать квитанцию по схеме `S00` §2; записать в `canonical_metadata_deltas` для барьера `T33` проверку `W10` (`php tools/bin/workspace check`) и верификацию квитанции `enrollment`.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Все существующие тесты `docker/compose.tools.yaml` и `tools/tests/compose-prod-hardening.sh`.
- Правила `W1..W9` в `tools/bin/workspace check`.

### Намеренно обновляется
- `tools/tests/new-service-check-readonly.php`: обновляется под удаление `writeComposeProfiles()` и новую проверку чистоты `compose.yaml`.
- `tools/tests/workspace-negatives.sh`: обновляется под новое правило `W10` (проверка запрета legacy `svc-*`/`app`/`/home/` в `compose.yaml`).

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T31

# 1. Полная проверка compose.yaml, workspace-env (rootless + >=2.24.4) и live dev-contour enrollment
bash tools/tests/dev-contour.sh \
  2>&1 | tee storage/hybrid/modernization/T31/dev-contour.log

# 2. Read-only проверка генератора new-service и чистоты compose.yaml
php tools/tests/new-service-check-readonly.php \
  2>&1 | tee storage/hybrid/modernization/T31/new-service-check-readonly.log

# 3. Негативные тесты workspace (включая W10)
bash tools/tests/workspace-negatives.sh \
  2>&1 | tee storage/hybrid/modernization/T31/workspace-negatives.log

# 4. Прямые проверки CLI
tools/bin/workspace-env check \
  2>&1 | tee storage/hybrid/modernization/T31/workspace-env-check.log
php tools/bin/new-service --check \
  2>&1 | tee storage/hybrid/modernization/T31/new-service-check.log

# 5. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T31 \
  2>&1 | tee storage/hybrid/modernization/T31/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T31 \
  2>&1 | tee storage/hybrid/modernization/T31/plan-check-evidence.log
```

### Ожидаемые результаты
- Все команды завершаются с exit code `0`, `skipped = 0`.
- `enrollment-receipt.json` подтверждает `binding_mode: "mixed"`, `live_edges: ["public->school:school.enrollment.activate"]`, `synthetic_edges: ["identity-fixture"]`.
- После `dev-contour.sh` в `docker ps -a` и `docker network ls` нет оставшихся ресурсов `edufy-contour-enrollment-*`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Локальные `pgsql` (порт `127.0.0.1:5440`) и `redis` (порт `127.0.0.1:6385`) и имена их volumes (`pgsql_data`, `redis_data`) в `compose.yaml` сохранены без изменений.
  - `docker/compose.tools.yaml` и `tools/bin/suite` не затронуты.
- **Безопасный откат:**
  - Откат коммита `T31` полностью обратим, не затрагивает production compose (`compose.prod*.yaml`) и не меняет схему БД.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T31.json` (`reviewer_traps_verified`):

- [ ] В `compose.yaml` полностью отсутствуют `app`, `vite`, `queue`, `scheduler`, `reverb`, `docs`, `vite_node_modules`, `svc-*` и пути `/home/vostrikov/`; образы `pgsql` и `redis` закреплены по `@sha256:`.
- [ ] `tools/bin/new-service` больше не генерирует блок `svc-*`, а `new-service --check` / `W10` падает при возврате legacy-сервисов или `/home/` в `compose.yaml`.
- [ ] `tools/bin/workspace-env` уважает явный `DOCKER_HOST` и не-default `docker context`, ищет rootless `docker.sock` только как fallback, и завершается с exit code `2` при `docker compose < 2.24.4` до создания любых ресурсов.
- [ ] `tools/bin/dev-contour verify enrollment` реально прогоняет HTTP Wire `public-http -> school-http` + disposable PG 16 `tmpfs` + K1 + E1 + idempotent replay и гарантированно удаляет контейнеры/тома/сети в `trap`.
- [ ] В квитанции `enrollment` честно указаны `binding_mode: "mixed"` и `synthetic_edges: ["identity-fixture"]` (никогда не выдаёт `mixed` за `live`).
- [ ] `git diff --name-only` строго внутри `write_scope` `T31` (не затронуты `compose.prod.yaml`, `compose.prod.files.yaml` и прочие `GEN`-файлы).

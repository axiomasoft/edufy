# S16: Сценарный Dev-контур, Supply Chain Attestations (SBOM + SLSA v1) и Binding Evidence Admission

> **Применяется к задачам:** `T31`, `T37`, `T38` (и барьеры `T33`, `T41`)
> **Реальные исходники (`6503d7ba6`):**
> - `compose.yaml:1-717` (удалённый root `app`/`vite`/`queue`/`scheduler` с `/home/vostrikov/projects/packages/{azguard,chatom}` на `L19-20` + legacy `svc-*` блок `L143-633`)
> - `tools/bin/new-service:65-125` (`writeComposeProfiles()` генерирует `svc-*` в `compose.yaml`)
> - `tools/bin/workspace:25,100-115` (проверка `W10`)
> - `tools/bin/workspace-env:1-88` (нет auto-detect rootless Docker и нет проверки `docker compose version >= 2.24.4`)
> - `tools/bin/image:1-250` (`docker build` без BuildKit `--sbom`/`--provenance` и без OCI/containerd/registry exporter)
> - `tools/bin/test:600-668` (`retainJUnit` и `finish` не записывают `binding_mode` и `synthetic_edges`)
> - `tools/bin/release-admit:1-250`
> - `tools/tests/release-acceptance.json:1-366` и `tools/tests/release-acceptance.sh:1-120`

---

## 1. Сценарный Dev-контур, очистка `compose.yaml` и rootless Docker (`T31`)

### 1.1. Удаление retired root app и legacy `svc-*` из `compose.yaml` и `tools/bin/new-service`
1. Из корневого `compose.yaml` **полностью удаляются**:
   - сервисы `app`, `vite`, `queue`, `scheduler` (включая захардкоженные `${AZGUARD_PATH:-/home/vostrikov/projects/packages/azguard}` и `${CHATOM_PATH:-/home/vostrikov/projects/packages/chatom}` на `L19-20`), а также закомментированные `reverb`/`docs` и неиспользуемый volume `vite_node_modules`;
   - весь блок `# BEGIN generated service profiles ... # END generated service profiles` (`svc-admin`, `svc-ai`, `svc-ai-worker`, ... `svc-student`).
   В корневом `compose.yaml` остаются **только** общие локальные инфраструктурные сервисы (`pgsql` с закреплённым образом `pgvector/pgvector:pg16@sha256:a36250871de0833b8757561c72f2477ef1ddd1101afa4e617fb552e0de514c6b` и `redis` с `redis:7-alpine@sha256:6ab0b6e7381779332f97b8ca76193e45b0756f38d4c0dcda72dbb3c32061ab99`) + сеть `edufy_network` + volumes `pgsql_data`, `redis_data`.
2. В `tools/bin/new-service`:
   - функция `writeComposeProfiles()` удаляется (больше не модифицирует и не проверяет блок `svc-*` в `compose.yaml`);
   - `tools/bin/new-service --check` (проверка `W10` в `tools/bin/workspace:100-115`) проверяет, что в `compose.yaml` **отсутствуют** `app:`, `vite:`, `queue:`, `scheduler:`, `svc-*` и пути `/home/`, а генерация `apps/<id>/*` совпадает с деревом;
   - обновить `tools/tests/new-service-check-readonly.php` и `tools/tests/workspace-negatives.sh` под новое поведение `W10`.

### 1.2. Rootless Docker auto-detect и проверка `docker compose >= 2.24.4` в `tools/bin/workspace-env`

В `tools/bin/workspace-env` добавляются две обязательные проверки (выполняются **ДО** создания любых контейнеров/сетей/томов в `check` и `run`):

1. **Rootless Docker auto-detect с уважением явного `DOCKER_HOST` и Docker context:**
   - Приоритет 1: если в окружении явно задан `DOCKER_HOST` → **не трогать**!
   - Приоритет 2: если `docker context show` возвращает непустой контекст, отличный от `default` (или у `default` демон уже отвечает на `docker info`) → **не трогать**!
   - Приоритет 3 (fallback): если `docker info` не подключился, и существует сокет `${XDG_RUNTIME_DIR:-/run/user/$(id -u)}/docker.sock` → выставить `DOCKER_HOST=unix://${sock}` в `env` и перепроверить `docker info`.
2. **Проверка минимальной версии `docker compose >= 2.24.4`:**
   - Выполнить `docker compose version --short` (убрать ведущий `v` и суффиксы `-desktop.1`/`+...`), распарсить `(major, minor, patch)` и сравнить с `(2, 24, 4)`.
   - При версии `< 2.24.4` (или отсутствии плагина) — немедленный fail-closed с `exit 2` и явным сообщением до запуска `docker compose up/run` (важно: директива `bind.create_host_path: false` и `volume.nocopy` критически зависят от Compose `>= 2.24.4`).

```python
# Фрагмент tools/bin/workspace-env
MIN_COMPOSE_VERSION = (2, 24, 4)

def detect_docker_env(env: dict[str, str]) -> dict[str, str]:
    if env.get("DOCKER_HOST"):
        return env
    ctx = subprocess.run(["docker", "context", "show"], env=env, capture_output=True, text=True)
    if ctx.returncode == 0 and ctx.stdout.strip() not in ("", "default"):
        return env
    probe = subprocess.run(["docker", "info", "--format", "{{.ServerVersion}}"], env=env, capture_output=True, text=True)
    if probe.returncode == 0:
        return env
    runtime_dir = env.get("XDG_RUNTIME_DIR") or f"/run/user/{os.getuid()}"
    rootless_sock = Path(runtime_dir) / "docker.sock"
    if rootless_sock.is_socket():
        env = dict(env, DOCKER_HOST=f"unix://{rootless_sock}")
    return env

def require_compose_version(env: dict[str, str]) -> tuple[int, int, int]:
    res = subprocess.run(["docker", "compose", "version", "--short"], env=env, capture_output=True, text=True)
    if res.returncode != 0:
        raise RuntimeError(f"docker compose plugin unavailable: {res.stderr.strip()}")
    raw = res.stdout.strip().lstrip("v")
    match = re.match(r"^(\d+)\.(\d+)\.(\d+)", raw)
    if not match:
        raise RuntimeError(f"cannot parse docker compose version: {raw!r}")
    ver = tuple(int(p) for p in match.groups())
    if ver < MIN_COMPOSE_VERSION:
        raise RuntimeError(
            f"docker compose >= 2.24.4 required (got {raw}); refusing to create resources"
        )
    return ver
```

### 1.3. Сценарный контур `docker/compose.scenarios.yaml` + CLI `tools/bin/dev-contour`

Вместо попытки поднимать все 14 сервисов одновременно на ноутбуке, вводится сценарный контур:
```bash
tools/bin/dev-contour list
tools/bin/dev-contour up enrollment [--run-id=<id>] [--keep]
tools/bin/dev-contour verify enrollment [--run-id=<id>] [--out=<receipt.json>]
tools/bin/dev-contour down enrollment [--run-id=<id>]
```

**Первый обязательный сценарий `enrollment` (`docker/compose.scenarios.yaml`):**
- `scenario-pgsql`: disposable `pgvector/pgvector:pg16@sha256:a36250871de0833b8757561c72f2477ef1ddd1101afa4e617fb552e0de514c6b` на `tmpfs` (никакого касания dev-базы!), инициализируемый через `tools/bin/db provision` + `db migrate public` + `db migrate school` + установка K1 (`installCanonicalReference`) и E1 (`integration.*` outbox).
- `identity-fixture`: лёгкий HTTP stub-контейнер на PHP built-in server внутри сети сценария, отдающий реальные Wire HTTP ответы для `identity.principals.*` / `identity.consents.*` (для честного разделения `binding_mode: mixed` с `synthetic_edges: ["identity.*"]`, в то время как ребро `public -> school` работает **100% live**!).
- `school-http`: реальный `apps/school` (`serversideup/php:8.5-fpm-nginx` / dev target) с `DB_USERNAME=school_runtime`, реальным Wire-обработчиком `school.enrollment.activate` и подключением к `scenario-pgsql`.
- `school-worker`: реальный воркер `apps/school` (`php artisan queue:work --queue=school` + outbox relay `carrier:relay`), доставляющий реальное событие `contingent.enrollment.activated` через `integration.deliveries` (E1).
- `public-http`: реальный `apps/public` (`Showcase`) с `DB_USERNAME=public_portal_runtime`, реальным `PUBLIC_SCHOOL_URL=http://school-http:8080` и подписанными Wire-ключами к `school-http`.

**Что проверяет `tools/bin/dev-contour verify enrollment` (реальный live HTTP + K1 + E1):**
1. Проверяет `docker compose version >= 2.24.4` через `tools/bin/workspace-env`.
2. Поднимает `enrollment` в изолированном project name `edufy-contour-enrollment-<run_id>` (все порты только на `127.0.0.1` ephemeral, `tmpfs` PG).
3. Выполняет реальный HTTP-запрос на `public-http` для активации заявки (`Showcase`), который по реальному HTTP Wire вызывает `school-http` (`school.enrollment.activate`) → создаёт зачисление в схеме `school` → публикует событие в `integration.deliveries` (E1) с использованием K1 (`public_portal`/`school` канонических справочников).
4. Проверяет повторный вызов с тем же `activation_operation_id` (D07): получает `200` idempotent replay, ровно 1 зачисление в `school` и ровно 1 событие в `integration.deliveries`.
5. Записывает квитанцию `--out=<receipt.json>` с `binding_mode: "mixed"`, `live_edges: ["public->school:school.enrollment.activate"]`, `synthetic_edges: ["identity-fixture"]`.
6. Гарантированно сносит стек (`docker compose down -v --remove-orphans`) в `trap` (если не указан `--keep`).

---

## 2. Supply Chain Attestations: BuildKit SBOM + SLSA Provenance (`T37`)

### 2.1. Почему классический Docker image store молча теряет attestations
Классический `docker build` / `docker buildx build --load` в legacy Docker daemon image store (без containerd image store) поддерживает только одноманифестный Docker Schema 2 image и **молча отбрасывает OCI Image Index и прикреплённые BuildKit attestation-манифесты (`in-toto` SBOM и SLSA Provenance)**!
Поэтому запрещено считать `--sbom=true --provenance=mode=max` выполненным, если сборка экспортируется только через `--load` в классический Docker store без верификации реальных attestation-манифестов на диске/в реестре.

### 2.2. Политика сборки `architecture/manifests/image-build-policy.json`

```json
{
  "schema_version": "edufy.image-build-policy.v1",
  "builder": {
    "require_buildkit": true,
    "min_buildx_version": "0.12.0"
  },
  "attestations": {
    "sbom": {
      "enabled": true,
      "format": "spdx",
      "predicate_type": "https://spdx.dev/Document",
      "generator_flag": "--sbom=true"
    },
    "provenance": {
      "enabled": true,
      "mode": "max",
      "version": "v1",
      "predicate_type": "https://slsa.dev/provenance/v1",
      "generator_flag": "--provenance=mode=max,version=v1"
    }
  },
  "exporters": {
    "allowed": ["oci-layout", "registry", "containerd-store"],
    "forbidden_for_release_attestation": ["classic-docker-load-only"]
  },
  "secret_hygiene": {
    "forbidden_build_arg_patterns": [
      "(?i)(password|secret|token|app_key|private_key|credential|auth_json|bearer)"
    ],
    "allowed_build_args": [
      "BASE_IMAGE",
      "SERVICE",
      "COMPOSER_OFFLINE",
      "BOOT_PROBE",
      "GIT_SHA",
      "LOCK_HASH",
      "BASE_DIGEST"
    ]
  }
}
```

### 2.3. Изменения в `tools/bin/image` и новый модуль `tools/bin/lib/image-attestations.php`

1. **Новые опции `tools/bin/image build <service>`:**
   - `--attest=auto|required|off` (по умолчанию `required` для release/OCI сборок, `auto` при локальном dev-вызове без `--oci-dir`/`--push`);
   - `--oci-dir=<path>` — экспорт в OCI image layout (`--output type=oci,dest=<path>/image.tar` или `type=local`/`oci` layout) с сохранением OCI Image Index + SBOM + Provenance на диске **без** необходимости внешнего registry!
   - `--push` — публикация в registry (`--output type=image,name=<ref>,push=true`) с сохранением OCI Image Index и прикреплённых attestations;
   - Если локальный демон использует containerd image store (`docker info -f '{{.DriverStatus}}'` содержит `driver-type: io.containerd.snapshotter.v1`), допускается `--output type=docker` / containerd store **только с последующей проверкой** через `docker buildx imagetools inspect` или `oci-layout` парсер.
2. **Жёсткая проверка Secret Hygiene (`assertBuildArgsSafe()`):**
   - `tools/bin/lib/image-attestations.php` проверяет каждый `--build-arg` против `image-build-policy.json` (`allowed_build_args` и `forbidden_build_arg_patterns`).
   - Любая попытка передать секрет через `--build-arg` (например `APP_KEY`, `DB_PASSWORD`, `COMPOSER_AUTH`, `GITHUB_TOKEN`) → немедленный отказ с exit `1`. (При `provenance=mode=max` все `build-arg` попадают в `resolvedDependencies` / `internalParameters` provenance-манифеста в открытом виде! Поэтому секреты допустимы только через BuildKit `--secret`, никогда через `--build-arg`).
3. **Команда верификации `tools/bin/image verify-attestations <service> (--oci-dir=<dir> | --digest=<ref@sha256:...>) [--out=<file>]`:**
   - Для OCI layout (`index.json` + `blobs/sha256/*`):
     1. Читает `index.json`, находит image manifest дайджеста и связанные attestation-манифесты с аннотацией `vnd.docker.reference.type = "attestation-manifest"` и `vnd.docker.reference.digest = <image_digest>`.
     2. Декодирует слои `application/vnd.in-toto+json`, проверяет:
        - наличие `predicateType === "https://spdx.dev/Document"` (непустой массив `predicate.packages`);
        - наличие `predicateType === "https://slsa.dev/provenance/v1"` (`predicate.buildDefinition.externalParameters` не содержит секретных значений; `subject[0].digest.sha256` совпадает с digest образа!).
   - Для registry / containerd digest: вызывает `docker buildx imagetools inspect --raw <ref@sha256:...>` и выполняет ту же проверку `in-toto` манифестов, привязанных именно к этому `admitted digest` (а не к «какому-нибудь соседнему файлу рядом»).
   - Результат записывается в `attestations.json` (прикладывается к `storage/hybrid/image/<service>/build.json` и проверяется в `tools/tests/image-attestations.sh`).

---

## 3. Binding Evidence Admission (`T38`: `binding_mode` в `tools/bin/test`, `release-acceptance.json` и `release-admit`)

### 3.1. Таксономия `binding_mode` (закрытый enum)

Ни один тест или квитанция не имеет права скрывать, использовались ли реальные HTTP/DB/Queue рёбра или дублёры (`double` / `Unavailable`). Вводятся ровно 4 допустимых значения:

| `binding_mode` | Строгое определение | Когда выставляется runner-ом / фикстурой |
|---|---|---|
| `live` | 100% задействованных в сценарии межсервисных и инфраструктурных рёбер работают с реальными процессами/PG/HTTP | `dev-contour` без stub-сервисов, прямые live PG probes (`k2-binding`, `school-rls-policy`) |
| `double` | Все межсервисные порты заменены in-process / fake / HTTP-double адаптерами (включая `ownerBoundaryFixtures` в `tools/bin/test`) | `tools/bin/test module ... --suite unit|application|integration`, `service ... --suite boot|component` |
| `mixed` | Часть межсервисных рёбер — реальные live-процессы, часть — фикстуры/дублёры (**обязателен непустой список `synthetic_edges[]`**) | `dev-contour enrollment` (`live`: `public->school`, `synthetic_edges`: `["identity-fixture"]`) |
| `unavailable` | Сценарий намеренно проверяет fail-closed поведение при привязанных `*\Unavailable\*` адаптерах | Тесты границ `SchoolUnavailableLocalReadContourTest`, `NativeHomeworkOwnerBoundaryTest` |

> **Запрещено (Fail-Closed):**
> 1. Отсутствие `binding_mode` в квитанции = **REJECT** (никогда не трактуется как `live`!).
> 2. `binding_mode === "mixed"` с пустым `synthetic_edges: []` = **REJECT**.
> 3. Заявка `binding_mode === "live"` при обнаружении в окружении runner-а `FAKE_DRIVERS` (`MESSENGER_DRIVER=fake`, `AICORE_LLM_DRIVER=fake` и т.д.) или активных `ownerBoundaryFixtures` = **REJECT** (`binding_mode` выводится runner-ом/фикстурой из реального runtime, а не произвольной строкой от вызывающего!).

### 3.2. Изменения в `tools/bin/test` и `tools/bin/lib/probe-results.php`

В `tools/bin/test` (в `finish()` и `retainJUnit()`, `L600-668`) каждая квитанция (`--out=<file>` и `<out>.raw/receipt.json`) дополняется обязательным блоком `evidence`:

```json
{
  "kind": "module",
  "target": "Contingent",
  "service": "school",
  "suite": "application",
  "status": "passed",
  "tests": 8,
  "passed": 8,
  "failed": 0,
  "errors": 0,
  "skipped": 0,
  "binding_mode": "double",
  "synthetic_edges": [
    "fake_drivers:MESSENGER_DRIVER,SOCIAL_DRIVER,BILLING_PAYMENT_DRIVER,AICORE_LLM_DRIVER,AICORE_VOICE_DRIVER",
    "owner_boundary_fixtures:identity,public"
  ],
  "receipt_binding": {
    "git_commit": "6503d7ba675645364dd5475f927e4c42a0a94125",
    "dirty_tree": false,
    "input_digest_sha256": "9c1185a5c5e9fc54612808977ee8f548b2258d31...",
    "image_digest": null,
    "junit_sha256": "a4f2...e910",
    "derived_by": "tools/bin/test"
  }
}
```

**Как runner выводит `binding_mode` автоматически (без ручного доверия):**
- `module --suite unit`: `binding_mode = "double"`, `synthetic_edges` содержит `no_database` + `FAKE_DRIVERS`.
- `module --suite application|integration` и `service --suite component`:
  - по умолчанию `binding_mode = "double"` (используются `FAKE_DRIVERS` и `ownerBoundaryFixtures` — все реально смонтированные фикстуры попадают в `synthetic_edges[]`);
  - если тест сам записал маркер `EDUFY_TEST_BINDING_MODE=unavailable` через проверенный файл метаданных внутри run storage (`$storage['root'].'/harness/binding-evidence.json'`), runner принимает `unavailable` (при условии что тест действительно относится к unavailable-границе);
  - `live` может быть выставлен **только** если `FAKE_DRIVERS` не применялись, `ownerBoundaryFixtures` пуст и runner не подменял внешние порты (например `package runtime --suite pgsql` → `live` для PG-уровня, или `dev-contour` для live-стека).

### 3.3. Обновление `tools/tests/release-acceptance.json` и `tools/bin/release-admit`

1. В `tools/tests/release-acceptance.json` каждый из сценариев контуров `01–08` получает явное поле `"required_binding_mode"` (`"live" | "double" | "mixed" | "unavailable"`), а для контура `01` добавляется live-сценарий `dev-contour verify enrollment` с `"required_binding_mode": "mixed"` и `"required_live_edges": ["public->school:school.enrollment.activate"]`.
2. В `tools/tests/release-acceptance.sh` при проверке квитанции каждого сценария:
   - проверяется наличие `binding_mode` в квитанции (отсутствие = `FAIL`);
   - проверяется иерархия достаточности:
     - требование `live` удовлетворяется **только** квитанцией `live`;
     - требование `mixed` удовлетворяется `live` или `mixed` (с проверкой `required_live_edges` и непустого `synthetic_edges`);
     - требование `double` удовлетворяется `live`, `mixed` или `double`;
     - требование `unavailable` удовлетворяется **только** `unavailable` (проверка fail-closed отказа при недоступном порте!).
3. В `tools/bin/release-admit`:
   - Добавляется опциональный (и обязательный при передаче `--acceptance-receipt=<file>` / в строгом релизном режиме) параметр `--acceptance-receipt=<file>` и `--attestations-dir=<dir>`:
     - проверяет, что `acceptance-receipt` привязан к тому же `--expected-revision` (совпадают `git_commit` и `input_digest_sha256` / `image_digest`);
     - отклоняет квитанцию без `binding_mode`, с `binding_mode` слабее `required_binding_mode`, с `skipped > 0` или с расхождением `git_commit`;
     - при передаче `--attestations-dir` (или при проверке registry digest) вызывает `tools/bin/lib/image-attestations.php` для верификации SPDX SBOM + SLSA v1 Provenance, привязанных к `admitted digest` каждого сервиса!
   - Все существующие тесты `tools/tests/release-admit.sh` и `tools/tests/release-acceptance-receipts.sh` сохраняют обратную совместимость и дополняются негативными тестами (отсутствие `binding_mode`, подмена `double` вместо `live`, подмена `git_commit` в квитанции, отказ `mixed` без `synthetic_edges`).

## 4. Чеклист ловушек ревьюера
- [ ] В `compose.yaml` нет `app`, `vite`, `queue`, `scheduler`, `svc-*` и нет пути `/home/vostrikov/`.
- [ ] `tools/bin/workspace-env` уважает явный `DOCKER_HOST` и не-default `docker context`, автоматически находит rootless `docker.sock` только при необходимости и падает до создания ресурсов при `docker compose < 2.24.4`.
- [ ] `tools/bin/dev-contour verify enrollment` реально прогоняет HTTP Wire `public-http -> school-http` + PG 16 tmpfs + K1 + E1 и гарантированно убирает ресурсы в `trap`.
- [ ] `tools/bin/image` не использует голый `--load` для подтверждения attestations; реальные `https://spdx.dev/Document` и `https://slsa.dev/provenance/v1` проверяются на самом `admitted digest` в OCI layout / registry / containerd store.
- [ ] `tools/bin/image` блокирует передачу любых секретов через `--build-arg`.
- [ ] В квитанциях `tools/bin/test` поле `binding_mode` выводится runner-ом, никогда не принимается «по умолчанию как live» при отсутствии, и квитанция криптографически привязана к `git_commit`, `input_digest_sha256` и `junit_sha256`.
- [ ] `tools/tests/binding-evidence.php` проверяет все негативные случаи (missing `binding_mode`, `mixed` без `synthetic_edges`, `double` против `required: live`, mismatch `git_commit`).

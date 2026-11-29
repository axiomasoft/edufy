---
id: T37
slug: image-attestation-export
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S16]
audits: [DEV, OPS]
evidence: plan/core-ench/evidence/T37.json
log_dir: storage/hybrid/modernization/T37
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T37: BuildKit SBOM (SPDX) + SLSA Provenance (`mode=max,version=v1`) с OCI/containerd/registry экспортом и проверкой attestations

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` сборщик образов `tools/bin/image` не производит и не верифицирует supply-chain attestations:

1. `tools/bin/image:226-233`: вызывает классический `docker build -f docker/app.Dockerfile -t $tag ...` без BuildKit-флагов `--sbom=true` и `--provenance=mode=max,version=v1` и без OCI/containerd/registry exporter.
2. **Ловушка классического Docker image store:** обычный `docker buildx build --load` в legacy Docker daemon store молча отбрасывает OCI Image Index и прикреплённые `in-toto` attestation-манифесты (SBOM и SLSA Provenance).
3. `tools/bin/image:228-232`: нет явной политики допустимых `--build-arg` и защиты от утечки секретов в `build-arg` (при `--provenance=mode=max,version=v1` все переданные `--build-arg` записываются в provenance-манифест в открытом виде!).
4. `tools/bin/image:35-47`: отсутствует подкоманда `verify-attestations`, проверяющая реальные `https://spdx.dev/Document` и `https://slsa.dev/provenance/v1` манифесты, криптографически привязанные к конкретному `admitted digest` образа.

**Цель задачи:** закрепить политику сборки в `architecture/manifests/image-build-policy.json`, реализовать библиотеку `tools/bin/lib/image-attestations.php`, добавить BuildKit SBOM + SLSA v1 Provenance, экспортеры OCI layout / registry / containerd store, secret hygiene для `--build-arg` и подкоманду `tools/bin/image verify-attestations`.

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5.
- `plan/core-ench/specs/S16-dev-evidence-and-supply-chain.md` — §2 (Supply Chain Attestations: BuildKit SBOM + SLSA Provenance, `image-build-policy.json`, `image-attestations.php`, `verify-attestations`) и §4 (чеклист ловушек ревьюера).
- `read_scope`:
  - `tools/bin/release-admit` (понять формат `build.json` / digest / labels, чтобы `T38` мог бесшовно подключить `tools/bin/lib/image-attestations.php` в `release-admit`).
- Проверить статус `plan/core-ench/evidence/T33.json` (`status === "done"`).

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `tools/bin/image`
- `tools/tests/image-catalogs.php`

### Разрешено создать (`create`)
- `tools/bin/lib/image-attestations.php`
- `tools/tests/image-attestations.sh`
- `architecture/manifests/image-build-policy.json`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T37.json`

### Только для чтения (`read_scope`)
- `tools/bin/release-admit`

### Не трогать / Out-of-Scope
- **НЕ редактировать `tools/bin/release-admit`** — его интеграция с `image-attestations.php` выполняется параллельно/в задаче `T38` (строго разделённый `write_scope` в волне 9!).
- **НЕ редактировать `docker/app.Dockerfile`** (принадлежит `T34` в этой же волне 9).
- **НЕ редактировать `GEN`-файлы** из `plan/core-ench/inventory/generated-files.json` и файлы других задач волны 9 (`T34`, `T35`, `T36`, `T38`, `T39`, `T40`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `architecture/manifests/image-build-policy.json`
Создать файл строго по схеме `S16` §2.2:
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
    "allowed": [
      "oci-layout",
      "registry",
      "containerd-store"
    ],
    "forbidden_for_release_attestation": [
      "classic-docker-load-only"
    ]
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

### Шаг 2. Создать `tools/bin/lib/image-attestations.php`
Пространство имён `EdufyTools` (с чистыми переиспользуемыми функциями, готовыми к вызову как из `tools/bin/image`, так и из `tools/bin/release-admit` в `T38`):

1. **`loadImageBuildPolicy(string $root): array`**
   - Читает `{$root}/architecture/manifests/image-build-policy.json`, валидирует `schema_version === 'edufy.image-build-policy.v1'`, наличие `attestations.sbom`, `attestations.provenance`, `exporters.allowed`, `secret_hygiene.allowed_build_args` и `secret_hygiene.forbidden_build_arg_patterns`.
2. **`assertBuildArgsSafe(array $buildArgs, array $policy): void`**
   - Принимает карту `name => value` (или список `"NAME=VALUE"`).
   - Проверяет каждый ключ:
     - ключ обязан входить в `$policy['secret_hygiene']['allowed_build_args']`;
     - ключ **не** должен матчиться ни с одним regex из `forbidden_build_arg_patterns` (переводя `(?i)` в PCRE-модификатор `/.../i`);
     - значение также не должно выглядеть как приватный ключ (`-----BEGIN ... PRIVATE KEY-----`) или `base64:` APP_KEY.
   - При нарушении → `throw new \RuntimeException("image-attestations: forbidden build-arg '{$name}' ...")`.
3. **`detectContainerdImageStore(string $dockerBin = 'docker'): bool`**
   - Запускает `$dockerBin info --format '{{json .DriverStatus}}'` и проверяет наличие `driver-type` со значением `io.containerd.snapshotter.v1`.
4. **`assertBuildxSupported(array $policy, string $dockerBin = 'docker'): string`**
   - Выполняет `$dockerBin buildx version`, парсит semver `(major, minor, patch)`, сравнивает с `$policy['builder']['min_buildx_version']` (`0.12.0`). При отсутствии buildx или старой версии → fail-closed `\RuntimeException`.
5. **`verifyOciLayoutAttestations(string $ociDir, array $policy, ?string $expectedDigest = null): array`**
   - Поддерживает как распакованный OCI layout каталог (`index.json` + `blobs/sha256/...`), так и `image.tar` внутри `$ociDir` (распаковывая во временную директорию с `unlink`/cleanup в `finally`, проверяя отсутствие path traversal и symlinks!).
   - Читает `index.json` (если top-level manifest указывает на nested OCI Image Index — рекурсивно разворачивает index blob!).
   - Находит:
     - целевой image manifest (с `digest`, и если передан `$expectedDigest`, проверяет точное совпадение!);
     - связанные attestation-манифесты, у которых в `annotations` строго заданы:
       - `vnd.docker.reference.type === 'attestation-manifest'`
       - `vnd.docker.reference.digest === <image_manifest_digest>` (криптографическая привязка именно к этому образу, а не к произвольному соседнему манифесту!).
   - Декодирует каждый слой attestation-манифеста с `mediaType === 'application/vnd.in-toto+json'`:
     - проверяет `_type === 'https://in-toto.io/Statement/v0.1'` или `'https://in-toto.io/Statement/v1'`;
     - проверяет, что `subject[]` содержит `digest.sha256` равный hex-части `<image_manifest_digest>` (без префикса `sha256:`);
     - для **`https://spdx.dev/Document`**: проверяет непустой `predicate.packages` (и сохраняет `spdx_version`, `package_count`);
     - для **`https://slsa.dev/provenance/v1`**: проверяет `predicate.buildDefinition`, прогоняет все ключи `externalParameters` / `internalParameters` через `forbidden_build_arg_patterns` (fail-closed при утечке секрета в provenance!), сохраняет `build_type`.
   - Если отсутствует хотя бы один из двух обязательных предикатов (SPDX SBOM или SLSA v1 Provenance) → fail-closed `\RuntimeException`.
   - Возвращает структурированный отчёт:
     ```php
     [
       'ok' => true,
       'policy_version' => $policy['schema_version'],
       'image_digest' => $imageDigest,
       'exporter' => 'oci-layout',
       'sbom' => ['predicate_type' => 'https://spdx.dev/Document', 'packages' => $pkgCount, 'digest' => $sbomLayerDigest],
       'provenance' => ['predicate_type' => 'https://slsa.dev/provenance/v1', 'mode' => 'max', 'digest' => $provLayerDigest],
       'secret_hygiene_ok' => true,
     ]
     ```
6. **`verifyRegistryOrContainerdAttestations(string $imageRefWithDigest, array $policy, string $dockerBin = 'docker'): array`**
   - Проверяет, что `$imageRefWithDigest` содержит `@sha256:[0-9a-f]{64}`.
   - Выполняет `$dockerBin buildx imagetools inspect --raw $imageRefWithDigest` для получения OCI Image Index, затем по найденным attestation-манифестам (`vnd.docker.reference.type === 'attestation-manifest'` и `vnd.docker.reference.digest === $digest`) запрашивает raw blobs / `imagetools inspect --format '{{json .SBOM}}' / '{{json .Provenance}}'` и применяет те же проверки SPDX + SLSA v1 + secret hygiene + привязки `subject[0].digest.sha256`.

### Шаг 3. Обновить `tools/bin/image`
1. Подключить `require __DIR__.'/lib/image-attestations.php';`.
2. Расширить поддерживаемые подкоманды (`L36-47`): `['build', 'inventory', 'verify-attestations']`.
3. В `build(string $service, string $tag, array $opts)`:
   - Прочитать политику `loadImageBuildPolicy($root)`.
   - Поддержать новые флаги:
     - `--attest=auto|required|off` (по умолчанию: `required`, если передан `--oci-dir` или `--push`; `auto` для локальной dev-сборки без `--oci-dir`/`--push`; `off` допустим только при отсутствии `--oci-dir`/`--push`, иначе fail-closed exit `64`!).
     - `--oci-dir=<dir>` — экспорт в OCI layout (`--output type=oci,dest=<dir>/image.tar` + проверка каталога без symlink traversal).
     - `--push` — публикация в registry (`--output type=image,name=<tag>,push=true`).
     - `--build-arg=<K=V>` (если передаются дополнительные) — ВСЕ build-args (включая внутренние `BASE_IMAGE`, `SERVICE`, `COMPOSER_OFFLINE`, `BOOT_PROBE`, `GIT_SHA`, `LOCK_HASH`, `BASE_DIGEST` и любые внешние) прогоняются через `assertBuildArgsSafe($buildArgsMap, $policy)` **до** запуска сборки!
   - **Выбор exporter и флагов BuildKit:**
     - Когда `--attest=required` или (`--attest=auto` и доступен `--oci-dir`/`--push`/containerd store):
       - Проверить `assertBuildxSupported($policy)`.
       - Если передан `--oci-dir=<dir>`: команда `docker buildx build --sbom=true --provenance=mode=max,version=v1 --output type=oci,dest=<dir>/image.tar ...`.
       - Если передан `--push`: `docker buildx build --sbom=true --provenance=mode=max,version=v1 --output type=image,name=<tag>,push=true ...`.
       - Если не переданы `--oci-dir` и `--push`:
         - при `--attest=required`: если `detectContainerdImageStore() === false` → **НЕМЕДЛЕННЫЙ FAIL-CLOSED** (`fail("image: --attest=required cannot use classic docker --load (it silently drops OCI attestations); pass --oci-dir=<dir>, --push, or enable containerd image store")`)!
         - если `detectContainerdImageStore() === true`: `docker buildx build --sbom=true --provenance=mode=max,version=v1 --load ...` с последующей верификацией digest.
         - при `--attest=auto` и классическом Docker store (локальный dev): предупредить в STDERR (`"image: classic docker store detected; local --load build has no OCI attestations (use --oci-dir or --push for attested release build)"`) и записать в `build.json` явное `"attestation_mode": "unattested_local_load"` (никогда не врать, что attestations есть!).
   - Если выполнялся `--oci-dir=<dir>` с `--attest=required`: сразу после сборки вызвать `verifyOciLayoutAttestations($ociDir, $policy)` и сохранить результат в `<oci-dir>/attestations.json` и в `storage/hybrid/image/<service>/build.json` (`attestations` секция).
   - **Сохранить staging из `T13`** (в т.ч. `docker/php`, `docker/nginx` и `/var/www/html/var/edufy-build/package-discover.status`), плюс добавить `tools/bin/lib/image-attestations.php` и `architecture/manifests/image-build-policy.json` в `$inputs` (`L218-219`), влияющие на `-dirty` статус `GIT_SHA`.
4. Реализовать подкоманду `verifyAttestations(string $service, array $opts): int`:
   - CLI: `tools/bin/image verify-attestations <service> (--oci-dir=<dir> | --digest=<ref@sha256:...>) [--expected-digest=<sha256:...>] [--out=<file>]`.
   - Загружает политику `loadImageBuildPolicy($root)`, вызывает `verifyOciLayoutAttestations(...)` или `verifyRegistryOrContainerdAttestations(...)`.
   - При передаче `--out=<file>` записывает JSON-квитанцию (`writeJson`), печатает `image verify-attestations <service>: OK (<image_digest>)` и выходит `0`; при любом нарушении печатает точную причину и выходит `1`.

### Шаг 4. Обновить `tools/tests/image-catalogs.php` и создать `tools/tests/image-attestations.sh`
1. В `tools/tests/image-catalogs.php`:
   - Сохранить все существующие проверки staging каталогов (`notifications`, `platform`, `school`, fail-closed при отсутствии каталогов).
   - Добавить проверку целостности `architecture/manifests/image-build-policy.json` через `loadImageBuildPolicy()` и проверку `assertBuildArgsSafe()` на стандартных 7 build-args `tools/bin/image`.
2. Создать `tools/tests/image-attestations.sh` (работает автономно с синтетическим OCI layout + опциональным реальным Buildx smoke, если Buildx установлен; **ноль `skipped` — все обязательные кейсы исполняются реально!**):
   - **Кейс 1 (Policy schema):** проверяет `architecture/manifests/image-build-policy.json` (`spdx`, `slsa.dev/provenance/v1`, `mode=max`, `version=v1`, запрет `classic-docker-load-only`).
   - **Кейс 2 (Secret hygiene — позитив + негатив):** разрешает `BASE_IMAGE`, `SERVICE`, `GIT_SHA`, `LOCK_HASH`, `BASE_DIGEST`, `COMPOSER_OFFLINE`, `BOOT_PROBE`; **блокирует** (`exit != 0`) `APP_KEY=foo`, `DB_PASSWORD=bar`, `COMPOSER_AUTH=baz`, `GITHUB_TOKEN=x`, `UNKNOWN_ARG=1`.
   - **Кейс 3 (Classic `--load` refusal):** при `--attest=required` без `--oci-dir`/`--push` на эмулированном классическом Docker store `tools/bin/image build` отказывает fail-closed (`exit 1`) с явным сообщением про потерю attestations.
   - **Кейс 4 (Валидный OCI layout):** собирает во временном каталоге валидный OCI layout (`oci-layout`, `index.json`, image manifest, attestation manifest с `vnd.docker.reference.type=attestation-manifest` и `vnd.docker.reference.digest=<image_digest>`, два `in-toto` слоя: `https://spdx.dev/Document` с пакетами и `https://slsa.dev/provenance/v1` с `subject[0].digest.sha256`) → `php tools/bin/image verify-attestations school --oci-dir=... --out=...` возвращает **`exit 0`** и валидный JSON.
   - **Кейс 5 (Негатив — отсутствует SBOM):** удаляет SPDX-слой → `verify-attestations` возвращает **`exit 1`**.
   - **Кейс 6 (Негатив — отсутствует SLSA v1 Provenance):** удаляет SLSA-слой → `verify-attestations` возвращает **`exit 1`**.
   - **Кейс 7 (Негатив — чужой/подменённый digest):** меняет `vnd.docker.reference.digest` или `subject[0].digest.sha256` на другой sha256 → `verify-attestations` возвращает **`exit 1`** (подтверждает привязку именно к `admitted digest`!).
   - **Кейс 8 (Негатив — секрет в provenance):** подкладывает `DB_PASSWORD` в `externalParameters` provenance → `verify-attestations` возвращает **`exit 1`**.

### Шаг 5. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T37.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "image_build_policy_manifest",
  "reason": "Added architecture/manifests/image-build-policy.json and tools/bin/lib/image-attestations.php for release-admit integration",
  "commands": [
    "php tools/bin/workspace check",
    "bash tools/tests/image-attestations.sh"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - Все проверки `tools/tests/image-catalogs.php` (точные байты каталогов `notifications`/`platform`, отсутствие утечки в `school`, отказ при missing release data).
  - Существующие команды `tools/bin/image build <service>` и `tools/bin/image inventory <service>` (инварианты `I1..I5`).
- **Намеренно дополняются:**
  - `tools/tests/image-catalogs.php`: дополняется валидацией `image-build-policy.json` и `assertBuildArgsSafe()`.
  - Новый тест `tools/tests/image-attestations.sh`: полная позитивная и негативная верификация BuildKit policy, secret hygiene, отказа классического `--load` при `--attest=required` и OCI layout attestations.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T37` и выполнить:

```bash
# 1. Тест attestations и secret hygiene (из execution.json)
bash tools/tests/image-attestations.sh 2>&1 | tee storage/hybrid/modernization/T37/image-attestations.log

# 2. Тест image-catalogs (из execution.json)
php tools/tests/image-catalogs.php 2>&1 | tee storage/hybrid/modernization/T37/image-catalogs.log

# 3. Проверка синтаксиса CLI и библиотеки
php -l tools/bin/image && php -l tools/bin/lib/image-attestations.php 2>&1 | tee storage/hybrid/modernization/T37/php-lint.log

# 4. Проверка соблюдения write_scope и квитанции
php tools/bin/plan-check --verify-diff T37 2>&1 | tee storage/hybrid/modernization/T37/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T37 2>&1 | tee storage/hybrid/modernization/T37/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- `image-attestations.sh` подтверждает все 8 кейсов (позитив + 6 негативных отказов + policy schema).

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Локальные вызовы `tools/bin/image build <service>` без `--oci-dir`/`--push` продолжают работать в режиме `--attest=auto` (явно маркируя `build.json` как `unattested_local_load` на классическом Docker store).
  - Релизные сборки с `--oci-dir` / `--push` / `--attest=required` гарантированно экспортируют и проверяют SPDX SBOM + SLSA v1 Provenance.
- **Безопасный откат:**
  - `git checkout tools/bin/image tools/tests/image-catalogs.php` + удаление 3 новых файлов (`image-attestations.php`, `image-attestations.sh`, `image-build-policy.json`).

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T37.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] `tools/bin/image` **никогда** не засчитывает классический `docker build --load` как attested release build (`--attest=required` падает fail-closed без `--oci-dir`/`--push`/containerd store).
- [ ] `verify-attestations` проверяет **оба** предиката (`https://spdx.dev/Document` с непустым `packages` и `https://slsa.dev/provenance/v1`) и проверяет криптографическую привязку `vnd.docker.reference.digest` + `subject[0].digest.sha256` к целевому `image_digest`.
- [ ] `assertBuildArgsSafe()` блокирует любые секретные и незадекларированные `--build-arg` (`APP_KEY`, `DB_PASSWORD`, `COMPOSER_AUTH`, `GITHUB_TOKEN`), а верификатор provenance дополнительно проверяет `externalParameters` на отсутствие секретов.
- [ ] `tools/bin/image` не использует `:latest` и включает `image-build-policy.json` и `image-attestations.php` в `$inputs` расчёта dirty-статуса `GIT_SHA`.
- [ ] `tools/bin/release-admit`, `docker/app.Dockerfile` и `GEN`-файлы не изменены в `T37`.

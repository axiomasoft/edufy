# Полная сверка обоих аудитов `tmp/` с живым кодом Edufy (`6503d7ba6`)

Источники:
- **Audit A**: `tmp/Архитектурный аудит Edufy и CRM.md`
- **Audit B**: `tmp/Архитектурный аудит платформы Edufy.txt`

## 1. Подтверждённые дефекты и скрытые мины → Покрытие задачами `T01..T46`

| # | Область | Источник | Статус сверки по коду | Точные файлы (снимок `6503d7ba6`) | Задачи |
|---|---|---|---|---|---|
| 1 | `ConfirmAiCheck` IO внутри `DB::transaction` | Audit A §4.2, B R1 | **CONFIRMED** | `modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php:33-83` | `T11` |
| 2 | `HomeworkTeacherDecisionService` IO (`ArchiveAttachments`) внутри `DB::transaction` + пропуск записи оценки при `$receipt->replayed` | **NEW (скрытая мина)** | **CONFIRMED** | `modules/school/Journal/src/Application/HomeworkDecision/HomeworkTeacherDecisionService.php:176,253-256` | `T11` |
| 3 | `ReviewAndReturn` IO (`ArchiveAttachments`) внутри `DB::transaction` | **NEW (скрытая мина)** | **CONFIRMED** | `modules/school/Journal/src/Application/Homework/ReviewAndReturn.php:29,49` | `T11` |
| 4 | Showcase: нет `activation_operation_id`, `ShowcaseServiceProvider` опускает `CallContext` | Audit A §4.2, B R1 | **CONFIRMED** | `modules/public/Showcase/src/ShowcaseServiceProvider.php:48-50`, `ActivateRequest.php:20-55`, `HttpEnrollmentService.php:38-41` | `T12` |
| 5 | Wire: блокирующий `pg_advisory_xact_lock` vs `lock_timeout=1000ms` (и конфликт с `WireDurabilityTest`) | Audit B R2, **NEW** | **CONFIRMED** | `packages/wire/src/Server/PostgresIdempotencyRegistry.php:46`, `Billing/.../WireDurabilityTest.php:272-322` | `T03` |
| 6 | Wire: `prepareCommand` вызывается до lookup (с учётом зависимости `revalidate()` в AiCore/Gov) | Audit A §4.2, B R2, **NEW** | **CONFIRMED** | `packages/wire/src/Server/WireKernel.php:77-90`, `RunRequestsHandlers.php:92-152`, `ReviewerAdmissionHandlers.php:36` | `T03` |
| 7 | Wire: `inputHash` не RFC 8785 JCS (`{}`==`[]`, `1.0`==`1`) + `char(64)` CHECK в БД | Audit B R2, **NEW** | **CONFIRMED** | `packages/wire/src/Server/WireKernel.php:154-173`, 14 миграций (`plan/core-ench/inventory/hash-stores.json`) | `T10`, `T19` |
| 8 | Wire: `BUDGETS` 2.0s < PG 5.0s, нет `Edufy-Deadline-Remaining-Ms`, `#[\NoDiscard]`, `curl_share_init_persistent`, outbound `traceparent` | Audit A §4.2, B R2 | **CONFIRMED** | `packages/wire/src/Client/WireClient.php:25,56,86,105-109`, `WireResult.php`, `CorrelationId.php:21` | `T28` |
| 9 | Outbox: `FencedConsumer` сжигает `max_attempts=8` на `out_of_order` (1s), нет jitter, окно 635s | Audit A §4.2, B R3 | **CONFIRMED** | `packages/outbox/src/FencedConsumer.php:20,84-88`, `tools/bin/db:473-483,613-616,650`, `Relay.php:320` | `T18` |
| 10 | Outbox: `IntentWorker` без claim token, lease и recovery зависших `submitting` (batch 20) | Audit A §4.2, B R3 | **CONFIRMED** | `packages/outbox/src/IntentWorker.php:25-50`, `2026_10_10_100200_delivery_fence_carriers.php:24-34` | `T04` |
| 11 | Outbox Readiness: `ReadinessController` читает только `carrier_outbox`, не диагностирует `integration.deliveries` | **NEW (уточнение)** | **CONFIRMED** | `packages/runtime/src/Http/ReadinessController.php:51-57`, `CarrierMetrics.php:24-31` | `T26` |
| 12 | AiCore: `ai.runs.request` синхронный fan-out до 6–7 Wire вызовов до HTTP 202 | Audit A §4.2, B §3.3 | **CONFIRMED** | `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php:46-141`, `StartAgentRun.php` | `T35` |
| 13 | AiCore: сессионный `pg_try_advisory_lock` в `ai:consents:apply/reconcile` (несовместим с пулером) | Audit A §4.3, B R5 | **CONFIRMED** | `modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php:306-336` | `T15` |
| 14 | AiCore: `AiTaskPayloadRetentionPolicy` привязан к `Unavailable`, нет `DETACH CONCURRENTLY` в AI-owner | Audit B R5, **NEW** | **CONFIRMED** | `modules/ai/AiCore/src/AiCoreServiceProvider.php:537`, `EnsureTaskPartitions.php:17-45` | `T22` |
| 15 | PostgreSQL `SECURITY DEFINER`: K1 без транзакции, 19 функций без `, pg_temp`, `db verify` не проверяет `pg_proc` | Audit A §4.3, B R5, **NEW** | **CONFIRMED** | `tools/bin/db:737,857-906,927,1359,1468,1699,1719,1759`, 16 миграций (`plan/core-ench/inventory/sql-functions.json`) | `T02` |
| 16 | PostgreSQL timeouts (`statement_timeout`, `lock_timeout`, `idle_in_transaction_session_timeout`) не применяются к ролям БД; `student` отсутствует в `resource-budgets.json` | Audit B §1/R5, **NEW** | **CONFIRMED** | `tools/bin/db:1146,1159-1161`, `architecture/manifests/resource-budgets.json` | `T09` |
| 17 | PostgreSQL RLS (`ENABLE+FORCE` + InitPlan + `SET LOCAL`) отсутствует; module suite идёт под superuser `edufy_baseline` | Audit A §4.3, B R5, **NEW** | **CONFIRMED** | `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php`, `ConnectionHygiene.php`, `SchoolOrg` | `T20`, `T27` |
| 18 | Docker: `stop_signal: SIGTERM` на 14 `*-http` (`fpm-nginx` / S6 требует `SIGQUIT`) + `COMPOSE_PARALLEL_LIMIT=1` + `build-report` внутри `storage` volume | Audit A §4.4, B R6, **NEW** | **CONFIRMED** | `tools/bin/compose-prod:43-47`, `docker/Makefile:197-199`, `docker/app.Dockerfile:40` | `T13` |
| 19 | Secrets: 41 одиночный `secrets: file:` bind mount (inode lock) + различие имён `APP_KEY` vs `app_key` | Audit A §4.4, B R6, **NEW** | **CONFIRMED** | `tools/bin/compose-prod:169-209`, `packages/runtime/src/FileSecrets.php:14-53` | `T21` |
| 20 | Student BFF: хардкод `session.driver=file` в `StudentServiceProvider`, сессии на tmpfs, Redis без AOF/maxmemory | Audit A §4.4, B R6, **NEW** | **CONFIRMED** | `apps/student/src/StudentServiceProvider.php:16-21`, `tools/bin/compose-prod:148-158,227-232` | `T21` |
| 21 | Student BFF Security: `workspace_validate_identity=false` по умолчанию; shallow denylist на `action_payload` и `finalizeRelayResult` | Audit B §4.2, **NEW** | **CONFIRMED** | `apps/student/config/student.php:11`, `apps/student/app/Workspace/AssistedProcessController.php:127-146,286` | `T05` |
| 22 | Production runtime policy: нет `PHP_FPM_PM_MAX_CHILDREN` на BFF, `memory_limit=1G` vs `512M` container, нет `cache.serializable_classes`, `TRUSTED_PROXY`, `alwaysOnOneServer`, `opcache.file_cache_read_only` | Audit A §4.4, B §4.4, **NEW** | **CONFIRMED** | `tools/bin/compose-prod:107-125,269-272`, `docker/php/php.ini:6`, `packages/runtime/src/Service.php:32` | `T34` |
| 23 | Identity `/documentation/`: PHP читает весь файл (`file_get_contents`) + SHA-256 на каждый запрос вместо Nginx `X-Accel-Redirect` | Audit B R6, **NEW** | **CONFIRMED** | `docker/nginx/default.conf:18-20,42-46`, `PrivateDocumentation.php:13-52` | `T43` |
| 24 | Files: `FileBytePurge:53` не совпадает с `FilesDisk:63-70`; `ServeReceipt` грузит до 32 MiB в RAM; нет `files:verify-recovery` и окна GC > PITR | Audit A §4.3, B §4.3, **NEW** | **CONFIRMED** | `FilesDisk.php`, `FileBytePurge.php:53`, `ServeReceipt.php:43`, `DownloadBytesController.php:42` | `T06`, `T23`, `T29` |
| 25 | Цикл `SchoolOrg <-> Contingent` в `composer.json` + 20 кросс-модульных `Domain\Models` импортов + `tools/deptrac/layers.yaml` не ловит горизонтальные связи + нет `NoImplicitQueryBuilderCall` | Audit A §4.1, B R4, **NEW** | **CONFIRMED** | `SchoolOrg/composer.json:8`, `Contingent/composer.json:10`, `tools/deptrac/layers.yaml`, `tools/bin/isolation:112` | `T16`, `T30` |
| 26 | `oasdiff` N/N-1 breaking-change gate отсутствует в CI | Audit A §4.2 | **CONFIRMED** | `.github/workflows/tests.yml`, `tools/bin/gate` | `T40` |
| 27 | `owned-tables.json` у Journal (2/20, нет `jrn_marks`) и всех prefix-модулей + 1609 legacy путей `Modules/...` в `data-ownership.json` | Audit A §4.5, B R7 | **CONFIRMED** | `tools/bin/lib/workspace.php:702`, `architecture/manifests/data-ownership.json`, `tools/bin/context-pack:108` | `T07` |
| 28 | `tools/bin/capabilities` regex слеп к Eloquent и замыканию `ai.runs.decide`; монолитный `context-pack` (68–140 КБ); нет `ctx locate/slice` | Audit A §4.5, B R4/R7 | **CONFIRMED** | `tools/bin/capabilities:190,225`, `tools/bin/context-pack`, `tools/bin/isolation` | `T14`, `T24` |
| 29 | `.claude/` содержит 54 drift-вхождения (`php8.4`, `artisan test`, `app/Actions/`, `/home/vostrikov/`) без gate в `docs-check` | Audit A §4.5, B R7 | **CONFIRMED** | `.claude/{agents,workflows,rules,commands,guidelines}/`, `tools/bin/docs-check` (`plan/core-ench/inventory/agent-drift.json`) | `T39` |
| 30 | `tools/bin/impact` расширяет правку одной операции в `contracts/<o>/**` до всего сервиса и всех потребителей | Audit A §4.4, B §4.5 | **CONFIRMED** | `tools/bin/impact:284-292`, `tools/bin/lib/impact-shadow.php` | `T32` |
| 31 | Legacy `app`/`svc-*` в `compose.yaml` + нет rootless Docker auto-detect и проверки Compose ≥ 2.24.4 + нет сценарного dev-контура (`Showcase + School + Identity`) | Audit A §4.4, B §3.4 | **CONFIRMED** | `compose.yaml`, `tools/bin/new-service`, `tools/bin/workspace-env` | `T31` |
| 32 | Нет `binding_mode` (`live`/`double`/`unavailable`) в квитанциях `test`, `release-admit`, `release-acceptance.json` | Audit A §4.4 | **CONFIRMED** | `tools/bin/test:621-637`, `tools/bin/release-admit`, `tools/tests/release-acceptance.json` | `T38` |
| 33 | Нет BuildKit SBOM / SLSA provenance (`mode=max,version=v1`) с сохранением attestations в OCI/containerd/registry | Audit A §4.4, B §4.4, **NEW** | **CONFIRMED** | `tools/bin/image`, `tools/bin/release-admit` | `T37` |
| 34 | Нет сквозного `traceparent` через `carrier_outbox` / `integration.publications` / `FencedConsumer` | Audit A §4.4, B §4.4 | **CONFIRMED** | `packages/kernel/src/Events/EventEnvelopeData.php`, `packages/outbox/src/*`, `tools/bin/db` | `T36` |
| 35 | Chassis Purity (`ScopeDescriptor`, параметризация `TenantSqlGuard`, запрет новых школьных литералов в `packages/*`) | Audit A §4.1/§6, B §6 | **CONFIRMED** | `packages/kernel/src/Tenancy/TenantKey.php`, `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php` | `T42` |

## 2. Ложные срабатывания и уже реализованные пункты аудитов (НЕ включаются как баги)

| Заявление в аудитах | Реальное состояние в `6503d7ba6` | Решение |
|---|---|---|
| Обновить Laravel `^13.8` до `>=13.17.0` (Audit B) | Во всех 14 `apps/*/composer.lock` уже закреплён `laravel/framework v13.35.0` | **Пропущено** (уже выполнено) |
| Отключить `prefetchLinks` в VitePress для приватной документации (Audit B) | Уже реализовано: `docs/.vitepress/config.mts:26` (`process.env.VITEPRESS_PRIVATE_DOCS !== '1'`) + `scripts/build-private-documentation.mjs:34` | **Пропущено** (уже выполнено; в `T43` сохраняется регрессионным тестом) |
| Удалить `zend_extension=opcache.so` и `disable_classes` (Audit B) | Отсутствуют в `docker/php/php.ini`, `docker/php/Dockerfile`, `docker/app.Dockerfile` | **Пропущено** (уже чисто) |
| Дельта `55 vs 58` событий E1 = осиротевшие/локальные маркеры (Audit A) | Все 55 уникальных имён совпадают 1-к-1; 3 события имеют обе версии `v1` и `v2` (`moderation.appeal.resolved`, `moderation.sanction.issued`, `platform.settings.snapshot_changed`) | **Пропущено** (ложное срабатывание) |
| Добавить БД-идемпотентность в `tools/bin/install` (Audit A/B) | `FirstAdminCommand.php:43` и `EnsureSchool.php:51` уже используют `pg_advisory_xact_lock` + `firstOrCreate` | **Пропущено** (уже реализовано) |
| Обновить `tools/bin/workspace-preflight` (Audit A) | Скрипта нет — это таргет `Makefile:25-26`, вызывающий `tools/bin/workspace-env check` | **Уточнено** → правится `tools/bin/workspace-env` в `T31` |
| Первичное подключение `shipmonk/composer-dependency-analyser` (Audit A) | Уже установлен (`1.8.4` в `tools/composer.lock`) и работает как blocking job через `tools/bin/isolation` | **Уточнено** → в `T30` усиливается покрытие/ratchet |
| 12 owner HTTP-контейнеров используют дефолт `PHP_FPM_PM_MAX_CHILDREN=20` (Audit A/B) | `tools/bin/compose-prod:107-125` уже выставляет `4` (school/content) и `2` (остальные 10 owners); отсутствует только на `admin-http` и `student-http` | **Уточнено** → закрывается для BFF в `T09` + `T34` |

## 3. Отложено до подтверждённых эксплуатационных триггеров (НЕ внедрять преждевременно)

| Технология / Изменение | Триггер внедрения | Подготовленный шов в этом плане |
|---|---|---|
| **PgBouncer ≥ 1.26 (dual-pool 6432/5432)** | Пик `pg_stat_activity > 70%` от `max_connections` (105+) или `cl_waiting > 0` (плюс устранение session locks в Platform `RunErasure`/`ResolveEffectiveRetention`) | `T09` (budgets/timeouts), `T15` (AI consent lease), `T20` (`SET LOCAL` tx helper) |
| **S3 Conditional Writes (`If-None-Match: "*"`) для Files** | Том > 500 ГБ, нарушение RTO или > 1 узла `files-http` | `T06`, `T23`, `T29` (`FilesDisk` конфиг + `ConditionalFileWrite` контракт + `files:verify-recovery`) |
| **PgQue / NATS JetStream / RabbitMQ** | Устойчивый поток > 200–500 событий/с или неустранимый MVCC bloat `integration.deliveries` | `T18`, `T26`, `T36` |
| **Temporal / RoadRunner / Kubernetes / Выделенный PG для pgvector / Octane** | Измеренные пороги из `plan/core-ench/inventory/baseline.json` | Не внедряется |
| **Вынос `axioma/chassis-*` в Private Packagist/Satis + Copier-шаблон для Flex CRM** | Старт активной разработки Flex CRM | `T42` (`ScopeDescriptor` seam + `ChassisProductLiteralTest` ratchet) |

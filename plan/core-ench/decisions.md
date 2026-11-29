# Закрытые архитектурные решения (ADRs) плана модернизации Edufy

> Этот документ фиксирует **все закрытые проектные решения** плана `plan/core-ench/`. Исполнитель (Codex GPT 6.2) обязан следовать им буквально и не имеет права подменять их альтернативными подходами.

## D01. Макротопология Edufy — эволюционная стабилизация (14 apps, 21 модуль, 1 PG 16)
- Сохраняются 14 Laravel-приложений (`12 owners + 2 BFF`), 21 модуль и единый кластер PostgreSQL 16 (12 схем + `integration`).
- **Отклонено:** слияние в единый монолит, дробление `school` на микросервисы, вынос БД по сервисам, немедленное внедрение Kafka/NATS/RabbitMQ/Temporal/Kubernetes/FrankenPHP/Octane.
- Все инфраструктурные выносы (PgBouncer, S3, PgQue/NATS, выделенный pgvector, K8s) остаются строго **trigger-gated** (`plan/core-ench/inventory/baseline.json`).

## D02. Wire Contention — `command_in_progress` (409, `retryable=true`, `Retry-After: 1`) с reader-first rollout
- В `PostgresIdempotencyRegistry::runCommand()` блокирующий `pg_advisory_xact_lock` заменяется на неблокирующий `pg_try_advisory_xact_lock` (с сохранением seed `6051` и точной формулы ключа `hash('sha256', $this->owner."\0".$this->activeKey)`, разделяемой с `Files\Application\Prepare\PreparedStatus.php:40`).
- Запрещено переиспользовать `conflict` или `idempotency_conflict` (оба объявлены non-retryable). Вводится новый `ErrorCode::CommandInProgress = 'command_in_progress'`: HTTP `409`, `retryable = true`, `outcome = unknown`, заголовок `Retry-After: 1`.
- Busy-ответ **никогда не записывается** в `*_wire_commands` как terminal outcome. `WireClient` **не повторяет** команды автоматически.
- **Reader-first совместимость:** сначала все клиенты/контракты учатся читать `command_in_progress`, затем переключатель поведения реестра (по умолчанию включён для новых развёртываний, конфигурируем для поэтапного rollout) активирует fast-fail `try_lock`.
- Доменные advisory locks (`enrollment:<school>:<student>`, seed `0` в `Contingent`) **не трогаются**.

## D03. Wire `prepareCommand` и фазы Replay
- Нельзя переносить `prepareCommand()` внутрь `runCommand()` (там открыта SQL-транзакция, и любой сетевой вызов упадёт по `wire.in_transaction`).
- Нельзя делать ранний `return $stored` без учёта `RunRequestsHandlers::revalidate()` (`L143-152`) и `ReviewerAdmissionHandlers::prepare()` (`L36`), которые опираются на observation-данные.
- Целевой порядок в `WireKernel`:
  1. `validate` → `current authorization` → предварительный read-only `registry->find()` (вне SQL TX).
  2. Если исход **сохранён**: вызвать `observeReplay()` (read-only наблюдение без reserve/prepare/create) → войти в `runCommand()` под `try_lock` → `revalidateCommand()` → вернуть replay (или `403`/`409`).
  3. Если исход **отсутствует**: выполнить `prepareCommand()` (вне SQL TX) → `runCommand()` под `try_lock` → `revalidateCommand()` → повторный `registry->find()` → выполнить handler + `remember()`.

## D04. Канонизация `inputHash` по RFC 8785 (JCS) через Expand → Dual-Read → Write
- Стандарт `ksort() + json_encode()` не соответствует RFC 8785 (теряет различие `{}` vs `[]`, не сортирует ключи по UTF-16 code units, не соблюдает ES2015 number serialization).
- Переход строго двухэтапный:
  - **T10 (Expand):** расширение колонок `input_hash` (и `actor_hash` в `Government`) с `char(64)` + `^[0-9a-f]{64}$` до `varchar(96)` с CHECK, допускающим как legacy 64-hex, так и версионный `^jcs-sha256-v1:[0-9a-f]{64}$`. Независимые хеши (`bil_reservations.request_hash`, `ai_tasks.request_hash`, K2 `prepare_input_hash`) не трогаются.
  - **T19 (Dual-Read + JCS Writer):** реализация полноценного `JsonCanonicalizer` (RFC 8785) поверх decoded-with-object-preservation (`stdClass` vs `array`), формат `jcs-sha256-v1:<sha256>`, проверка legacy-записей на replay без автоматического удаления legacy-верификатора через 30 дней (retention — минимум, а не срок смерти).

## D05. Outbox `FencedConsumer` и `IntentWorker`
- В `integration.deliveries` добавляется `out_of_order_deferrals integer NOT NULL DEFAULT 0 CHECK (out_of_order_deferrals >= 0)` (и `CHECK (attempts >= 0)`).
- `max_attempts` поднимается с `8` до `12` одновременно в `FencedConsumer::MAX_ATTEMPTS`, `integration.claimdelivery`, `retrydelivery`, `reclaimdelivery` и `tools/tests/delivery-fence.php`.
- В fenced `integration.releasedelivery()` после проверки `state = 'leased'`, `lease_token` и `lease_expires_at > clock_timestamp()`: `attempts = GREATEST(attempts - 1, 0)`, `out_of_order_deferrals = out_of_order_deferrals + 1`, задержка Equal Jitter `B = min(30s, 1s * 2^min(out_of_order_deferrals - 1, 5))` в интервале `[B/2, B]`.
- В `integration.retrydelivery()` и `Relay::failLocked()`: Equal Jitter `B = min(3600s, 5s * 2^min(GREATEST(attempts - 1, 0), 10))`, задержка `[B/2, B]`.
- В `IntentWorker` (`carrier_intents`): добавляются `claim_token uuid`, `submitting_lease_until timestamptz`, `updated_at timestamptz`, `attempt_count int`. Bounded claim (1 строка по умолчанию, настраиваемый лимит), fenced completion `WHERE id = ? AND claim_token = ?`, recovery просроченных `submitting` в `uncertain` (истечение lease НЕ означает, что внешний эффект не произошёл!).

## D06. Journal: Устранение IO внутри `DB::transaction` и потеря локального эффекта на Replay
- Выявлены **три** места с `ArchiveAttachments::archive()` внутри `DB::transaction`: `ConfirmAiCheck.php:77`, `ReviewAndReturn.php:49`, `HomeworkTeacherDecisionService.php:253`.
- Выявлен **четвёртый скрытый дефект**: `HomeworkTeacherDecisionService.php:176` пропускает локальную запись оценки при `$receipt->replayed === true`, что при падении после удалённого `ai.runs.decide` приводит к потере оценки в Journal!
- Решение:
  1. Новая таблица `school.jrn_homework_effects` (durable local-effect + archive intent state machine, связанная с `decision_operation_id`).
  2. `HomeworkTeacherDecisionService` становится единственным каноническим путём; при `$persistToJournal = true` локальная запись выполняется идемпотентно по `jrn_homework_effects` независимо от `$receipt->replayed`!
  3. `ArchiveAttachments` полностью выносится **за пределы** `DB::transaction` во всех трёх классах (`HomeworkTeacherDecisionService`, `ConfirmAiCheck`, `ReviewAndReturn`): внутри TX создаётся durable archive intent, `DB::afterCommit` даёт быстрый best-effort dispatch, а периодический console sweep гарантирует доставку при падении после commit.

## D07. Showcase: Стабильный `activation_operation_id` + Immutable Payload Custody
- В `public_portal.pub_enrollment_requests` добавляются `activation_operation_id uuid`, `activation_input_digest char(64)`, `activation_started_at timestamptz`.
- В TX1 под `lockForUpdate()` на заявке: если `activation_operation_id` пуст — генерируется UUIDv7 и фиксируется вместе с `activation_input_digest`; если уже задан — проверяется совпадение `activation_input_digest` (при расхождении входа — конфликт!).
- Между TX1 и TX2 (строго вне SQL TX) вызывается `HttpEnrollmentService::activate()` с сохранённым `CallContext(operationId: $activationOperationId, ...)`.
- `ShowcaseServiceProvider` передаёт фабрику контекста в `HttpEnrollmentService`, не допуская генерацию нового случайного UUID на повторе.

## D08. PostgreSQL 16: `SECURITY DEFINER`, Role Timeouts и Пилот RLS
- `installCanonicalReference()` (K1) в `tools/bin/db:857-906` оборачивается в единую транзакцию `beginTransaction() ... commit()`.
- Все `SECURITY DEFINER` функции (K1, K2, `integration.reconcilerecipients`, 16 миграционных триггер-функций через новые upgrade-миграции) получают `SET search_path = pg_catalog, pg_temp`; 15 `integration.*` функций сохраняют защищённый `SET search_path = pg_catalog, integration, pg_temp` (или полностью квалифицированные тела + `pg_catalog, pg_temp`).
- `tools/bin/db verify` проверяет 100% `pg_proc` записей с `prosecdef = true` на наличие `pg_temp` в конце `search_path` (и отсутствие незащищённых схем).
- `tools/bin/db provision()` применяет role-level `statement_timeout`, `lock_timeout`, `idle_in_transaction_session_timeout` из `resource-budgets.json` (отдельные значения для runtime vs maintenance/migrator). `student` BFF добавляется в `resource-budgets.json` с `db_connections = 0` и `http` FPM budget.
- **Пилот RLS:** включается на `school.org_calendar_days` (`ENABLE + FORCE ROW LEVEL SECURITY`, политика `USING` + `WITH CHECK` с InitPlan `(SELECT CASE WHEN current_setting('edufy.tenant_type', true) = 'school' THEN NULLIF(current_setting('edufy.tenant_id', true), '')::uuid ELSE NULL END)`). Примитив `TenantSqlTransaction` задаёт `set_config(..., true)` строго внутри короткой локальной SQL-транзакции (никогда не оборачивает весь `TenantContext::runFor()`). Доказательство выполняется под реальным `school_runtime` (не `edufy_baseline` superuser!) + прямой PDO negative + `EXPLAIN (ANALYZE, BUFFERS)` + тест `FORCE` под table owner.

## D09. Docker Production: `nocopy` Storage Initializer, `SIGQUIT`/`SIGTERM`, Dir-Mount Secrets, Redis AOF & `X-Accel-Redirect`
- Причина `COMPOSE_PARALLEL_LIMIT=1` — гонка Docker volume copy-up на `<service>_storage`. Устраняется переходом на `volume.nocopy: true` + idempotent `docker/php/init-storage.php` (с `flock` и version marker, запускаемый из того же admitted digest без сети/секретов) + перенос `build-report` за пределы volume `storage`. После этого параллельный rollout ограничивается безопасным порогом (например `4`).
- `stop_signal`: `SIGQUIT` для 14 `*-http` (`fpm-nginx` / S6 Overlay), `SIGTERM` для 12 `*-worker` и 11 `*-scheduler`.
- Секреты в `compose.prod.files.yaml`: read-only dir-mount каталога конкретного сервиса (`/run/secrets/<service>:ro`, `create_host_path: false`) + согласованное чтение `APP_KEY`/`DB_PASSWORD`/`wire.json` в `FileSecrets.php` + inode-проверка в `prod-doctor`.
- Student BFF: удаляется хардкод `config(['session.driver' => 'file'])` из `StudentServiceProvider.php:19-21`, включается `SESSION_DRIVER=redis`, Redis 7 получает `--appendonly yes --appendfsync everysec --maxmemory-policy noeviction` + `--maxmemory`. В `RuntimeServiceProvider` устанавливается `cache.serializable_classes = false` (или строгий allowlist).
- `TRUSTED_PROXY=local` + явный `$middleware->trustProxies(...)` в `packages/runtime/src/Service.php:32`.
- Identity `/documentation/`: `location ^~ /_internal_docs/ { internal; ... add_header Cache-Control "private, no-store" always; }` в Nginx (`^~` защищает от перехвата regex-правилом `~* \.(js|css)$` с `public, immutable`!) + `X-Accel-Redirect` из `DocumentationController`/`PrivateDocumentation` после проверки активной админ-сессии.

## D10. Границы модулей, PHPStan AST Facts & Прогрессивный контекст L0–L3
- Цикл `SchoolOrg <-> Contingent` разрывается созданием 5 новых контрактов/DTO в `SchoolOrg\Contracts` (`ClassRosterIntervals`, `ClassRosterIntervalsReader`, `SchoolAudienceReader`, `SchoolMembershipReader`, `SchoolMembershipData`), заменой импортов в 4 потребителях внутри `SchoolOrg` (`LocalSchoolMembershipReader`, `AttendanceReportDrafts`, `AttendanceReportRosterDrafts`, `StructureHandlers` — сами классы остаются на своих местах!), реализацией 3 адаптеров в `Contingent\Infrastructure\SchoolOrg\*` и удалением `edufy/contingent` из `SchoolOrg/composer.json` `require`.
- Горизонтальный Deptrac (`tools/deptrac/modules-{school,commerce,content,community}.yaml`) + `modules-baseline.yaml` ratchet фиксируют текущие 20 кросс-модульных `Domain\Models` нарушений и блокируют любые новые. `NoImplicitQueryBuilderCall` включается в генерируемом PHPStan конфиге `tools/bin/isolation:112` (не в legacy `phpstan.neon`).
- Пять PHPStan 2.3 Collectors (`WireHandlerBinding`, `ContainerPortBinding`, `EloquentTableAccess`, `CallEdge`, `CapabilityUse`) сводятся в main-process через `CollectedDataNode` в `architecture/generated/ast-facts/<service>.json`.
- Плоский CLI `tools/bin/ctx` (`locate` L1, `slice` L2) и `tools/bin/context-pack --compact` работают за миллисекунды без бута Laravel/PHPStan поверх `ast-facts/*.json` и исправленного `data-ownership.json` (0 legacy путей `Modules/...`, все 21 модулей включая `jrn_marks` по приоритету `owner_module > owns_tables > owns_prefixes`).
- Все 54 drift-вхождения в `.claude/` (`php8.4`, `artisan test`, `app/Actions/`, `/home/vostrikov/`) вычищаются и закрепляются негативным gate в `tools/bin/docs-check`.

## D11. Chassis Purity (Подготовка к Flex CRM без преждевременного расщепления)
- В `packages/kernel` вводится `ScopeDescriptor` (при сохранении 100% совместимости `TenantKey` для Edufy), в `packages/runtime` — параметризация `TenantSqlGuard`/`TenantSchoolColumnMetadataCache` с non-school фикстурой в тесте (`workspace_id`), а в `tools/tests/static-arch/ChassisProductLiteralTest.php` — baseline-ratchet, запрещающий **любые новые** школьные литералы (`school_id`, `ministry`, `club`, `student`, `edufy`) в `packages/*`.
- Внешний Packagist/Satis репозиторий и Copier-шаблон выносятся только при старте реальной разработки Flex CRM.

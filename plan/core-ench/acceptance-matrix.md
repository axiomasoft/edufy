# Приёмка модернизации ядра

В квитанциях кандидата `c15586e6f` 37 задач имели статус `done`, восемь проверок реализации и финальная квалификация оставались `blocked`. Исходные квитанции доступны в Git по этому коммиту. Приёмка актуального кандидата требует результатов на PostgreSQL 19 и PHP 8.6.

| Ранее открытая проверка | Требуемый результат |
|---|---|
| T05, T06, T08 | Полный Student component, Files unit и Files integration для FileLifecycleTest, CanonicalBytePurgeTest, UploadProtocolTest. Проверка таблиц Journal, контекста и контрактов. |
| T11 | Journal integration для HomeworkTeacherDecisionJourneyTest, HomeworkWorkflowTest, HomeworkEffectRecoveryTest и AiAssessmentConfirmContourTest. |
| T13 | `tools/tests/compose-prod-hardening.sh`, `tools/tests/production-storage-init.sh` и `tools/tests/release-admit.sh`. |
| T15 | AiCore integration для ConsentWorkerRecoveryTest, ConsentCascadeDeliveryTest, BiometricConsentEventTest. |
| T16, T17 | SchoolOrg unit/integration, Contingent integration, Showcase enrollment integration. Установленная БД проходит `db verify`, изоляция всех сервисов и повторная генерация AST для ai, school и student дают воспроизводимый результат. |
| T46 | Успешные workspace, contracts, docs-check, static-arch и gate, 15 сценариев ниже, 8 бенчмарков, сборка и инвентаризация 14 образов с SPDX/SLSA, release-acceptance и release-admit. |

Фиксируйте SHA кандидата, команду, код выхода, число тестов и путь к артефакту в `storage/hybrid/`. Для каждого сценария нужен фактический запуск. Полный каталог порогов и seed для бенчмарков находится в `architecture/manifests/core-benchmark-scenarios.json`.

## 1. Обязательные аварийные и конкурентные сценарии (`T46`)

| # | Сценарий отказа / гонки | Проверяемый инвариант | Задача-владелец | Целевой тест / команда |
|---|---|---|---|---|
| F01 | Потеря HTTP-ответа `school.enrollment.activate` после коммита в Contingent | Повтор `ActivateRequest` использует прежний `activation_operation_id`, получает replay `200`, 0 дублей зачислений | `T12`, `T31` | `tools/bin/suite public Showcase integration --filter=EnrollmentActivationContourTest` + live-pair `tools/tests/dev-contour.sh` |
| F02 | Crash между удалённым `ai.runs.decide` и локальным коммитом `Journal` | Повтор при `$receipt->replayed = true` всё равно доводит локальную запись оценки `jrn_marks` через `jrn_homework_effects` без дубля | `T11` | `tools/bin/suite school Journal integration --filter=HomeworkEffectRecoveryTest` |
| F03 | Crash между локальным коммитом оценки `Journal` и вызовом `Files::archive` | Оценка сохранена, `ArchiveAttachments` никогда не вызывается внутри `DB::transaction`, sweep доводит архивацию идемпотентно | `T11` | `tools/bin/suite school Journal integration --filter=HomeworkEffectRecoveryTest` |
| F04 | Конкурентный дубль одной wire-команды (детерминированный барьер замка) | Второй процесс мгновенно получает `409 command_in_progress` (`retryable=true`, `Retry-After: 1`, `outcome=unknown`), не пишет terminal outcome; после release повтор возвращает `200` replay; 1 debit | `T03` | `php tools/tests/wire-command-contention.php` + `tools/bin/suite commerce Billing integration --filter=WireDurabilityTest` |
| F05 | 50 циклов `out_of_order` (gap ревизии) в `FencedConsumer` | 0 dead-letter событий; `out_of_order_deferrals` растёт, `attempts` компенсируется fenced `releasedelivery`, при появлении `R` обе ревизии применяются в порядке | `T18` | `bash tools/tests/delivery-fence.sh` + `php tools/tests/delivery-retry-policy.php` |
| F06 | Stale delivery / intent claim token после истечения lease | Устаревший воркер не может `ack`/`release`/`confirm` чужую аренду и не меняет счётчики; просроченный `submitting` переводится в `uncertain` без слепого повтора | `T04`, `T18` | `php tools/tests/intent-worker-recovery.php` + `bash tools/tests/delivery-fence.sh` |
| F07 | Cross-tenant read/write под `school_runtime` (прямой PDO в обход `TenantSqlGuard`) + проверка `FORCE` под table owner | 0 чужих строк возвращено, кросс-школьный `INSERT`/`UPDATE` отклонён RLS, пустой контекст fail-closed, `EXPLAIN (ANALYZE, BUFFERS)` подтверждает InitPlan на PostgreSQL 19 | `T20`, `T27` | `php tools/tests/school-rls-policy.php` + `tools/bin/suite school SchoolOrg integration --filter=CalendarDayRlsTest` |
| F08 | Повторная / параллельная инициализация `<service>_storage` volume с `nocopy: true` | `init-storage.php` идемпотентен под `flock`, не ломает существующие файлы и права, `build-report` читается из immutable пути образа | `T13` | `bash tools/tests/production-storage-init.sh` |
| F09 | Атомарная ротация секрета через `mv` в dir-mount каталоге сервиса | Новый inode виден контейнеру, `prod-doctor` / `secret-mount-check.php` фиксирует актуальность, `FileSecrets` читает `APP_KEY`/`DB_PASSWORD`/`wire.json` без одиночных file-bind mounts | `T21` | `bash tools/tests/production-secrets.sh` |
| F10 | Рестарт `student-http` и рестарт Redis 7 (Multi-Part AOF `everysec`) | Сессия ученика сохраняется после рестарта контейнера и Redis; отзыв сессии в Identity немедленно даёт `401`; вложенные authority-ключи в `action_payload` отклоняются | `T05`, `T21` | `php tools/bin/test service student --suite component` + `bash tools/tests/compose-session-cookie.sh` |
| F11 | Совместное восстановление БД (PITR) и тома `Files` + `FileBytePurge` | `FileBytePurge` удаляет канонический ключ `FilesDisk` только за окном GC > PITR; `files:verify-recovery` сверяет SHA-256 всех активных привязок без удаления данных | `T06`, `T23`, `T29` | `tools/bin/suite files Files integration --filter=FileRecoveryVerificationTest` |
| F12 | Mixed legacy 64-hex и `jcs-sha256-v1:` wire replay (RFC 8785) | Legacy записи реплеятся корректно; новые пишутся в `jcs-sha256-v1:`; `{}` и `[]` дают разные хеши; порядок UTF-16 и чисел соответствует RFC 8785 | `T10`, `T19` | `php tools/tests/wire-fingerprint-compatibility.php` + `packages/wire` PHPUnit |
| F13 | Экспорт и верификация BuildKit SBOM + SLSA Provenance (`mode=max,version=v1`) + `binding_mode` в `release-admit` | Admitted digest несёт проверяемые attestations в OCI/containerd/registry store; `release-admit` отклоняет квитанции без `binding_mode` или с `synthetic`-подменой live-требования | `T37`, `T38` | `bash tools/tests/image-attestations.sh` + `bash tools/tests/release-admit.sh` |
| F14 | `SECURITY DEFINER` + role timeouts + `db verify` на чистой и обновлённой БД | 0 функций `prosecdef=true` без `pg_temp` в конце `search_path`; K1 установлен в транзакции; runtime-роль получает `statement_timeout`/`lock_timeout`/`idle_in_transaction_session_timeout` на новом LOGIN | `T02`, `T09` | `php tools/tests/db-function-security.php` + `php tools/tests/db-role-timeouts.php` + `bash tools/tests/db-clean-install.sh` |
| F15 | Прогрессивный контекст L0–L3 + AST facts + `.claude/` drift gate | `jrn_marks` присутствует в `owned-tables.json` и `ctx locate`; `ctx slice ai.runs.decide` разрешает замыкание `$runs`; 0 ссылок на `php8.4` / `artisan test` / `Modules/` в `.claude/` и `data-ownership.json` | `T07`, `T14`, `T24`, `T39` | `php tools/tests/ast-facts.php` + `php tools/tests/ctx.php` + `bash tools/tests/docs-check.sh` |

## 2. Воспроизводимые сценарии производительности (`T44` `tools/bin/core-benchmark`)

| Бенчмарк | Что измеряется (cold & warm, p50/p95/p99) | Целевой сигнал улучшения |
|---|---|---|
| `wire_duplicate_contention` | Время отклонения параллельного дубля lock-admission (`409`) и replay (`200`) | Lock-admission `< 50 ms` вместо обрыва по `1000 ms` `lock_timeout` |
| `ai_runs_request_budget` | Число внешних HTTP-вызовов и суммарная latency `ai.runs.request` | Укладывается в `sensitive` бюджет `8000 ms` с отсечением по `Edufy-Deadline-Remaining-Ms` |
| `delivery_gap_throughput` | Обработка 50 gap-ревизий + восстановление порядка | `0` dead-letter, предсказуемый Equal Jitter |
| `rls_calendar_reader` | `ScheduleSourceReader` / `ClassTermContextEloquentReader` с RLS vs без RLS на PostgreSQL 19 | `EXPLAIN` InitPlan, p95 оверхед `< +5%` (или `< +1 ms`) на индексированном запросе |
| `files_streaming_download` | Peak PHP RSS при выдаче файла 32 MiB (`ServeReceipt`) | Постоянный RSS (streaming / `X-Accel-Redirect`) вместо `+32 MiB` буфера в PHP |
| `identity_docs_accel` | Throughput и PHP-FPM CPU при отдаче `/documentation/` ассетов | Отдача через Nginx `X-Accel-Redirect` без `file_get_contents` + `sha256` в PHP |
| `agent_context_lookup` | Размер выхода (байты) и latency `ctx locate` + `ctx slice` vs полный `context-pack` | Сокращение стартового контекста `≥ 75%` (цель `≤ 16.5 КБ` вместо `68–140 КБ`), cold/warm `< 300 ms` |
| `storage_init_parallel` | Время инициализации storage volumes для 14 сервисов | Параллельная инициализация и rollout вместо последовательного `COMPOSE_PARALLEL_LIMIT=1` |

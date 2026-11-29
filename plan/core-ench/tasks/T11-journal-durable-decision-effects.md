---
id: T11
slug: journal-durable-decision-effects
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S04]
audits: [TX, NEW]
evidence: plan/core-ench/evidence/T11.json
log_dir: storage/hybrid/modernization/T11
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T11: Вынести `ArchiveAttachments` и AI IO из `DB::transaction` (`ConfirmAiCheck`, `ReviewAndReturn`, `HomeworkTeacherDecisionService`, `RejectAiCheck`) + durable local-effect recovery

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` в модуле `Journal` (`apps/school`) выявлены четыре критических дефекта транзакционных границ и восстановления локальных эффектов:

1. **`modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php:33-83` (`L43, 47, 48, 77, 79`):** внешние сетевые вызовы `AgentTaskReader`, `TaskConfirmation::confirm()` и `ArchiveAttachments::archive()` (`L77`) выполняются **внутри** `DB::transaction()` под `lockForUpdate()` на `jrn_submissions`, что вызывает отказ `wire.in_transaction` на реальном HTTP-клиенте и удерживает row-lock во время сети.
2. **`modules/school/Journal/src/Application/Homework/ReviewAndReturn.php:29-50` (`L49`):** `$this->archives->archive(...)` вызывается **внутри** `DB::transaction()` сразу после `submission.return`.
3. **`modules/school/Journal/src/Application/HomeworkDecision/HomeworkTeacherDecisionService.php:177-278` (`L253-256`):** `$this->archives->archive(...)` вызывается **внутри** `DB::transaction()` при `decisionKind === 'record_official_mark'`; сбой `files` откатывает уже подтверждённую оценку после удалённого `ai.runs.decide`.
4. **Скрытый дефект потери локального эффекта на Replay — `HomeworkTeacherDecisionService.php:176` (`if ($persistToJournal && ! $receipt->replayed)`) и `L89` (`if ($persistToSubmission && ! $receipt->replayed)`):** если удалённый `ai.runs.decide` зафиксировался, а процесс `school` упал до локального коммита в `Journal`, то при повторе с тем же `decisionOperationId` AI возвращает `$receipt->replayed === true`, и ветка `! $receipt->replayed` **пропускает** локальную запись в `jrn_marks` и перевод `jrn_submissions` в `returned` (необратимый split-brain!).
5. **Дополнительно — `modules/school/Journal/src/Application/Homework/RejectAiCheck.php:28-81` (`L72, L80`):** вызовы `$this->tasks->status()` и `$this->confirmation->reject()` также выполняются внутри `DB::transaction()`.

**Цель задачи:** ввести durable-таблицу `school.jrn_homework_effects` и два компонента (`PersistHomeworkDecisionEffect`, `ApplyHomeworkArchiveIntent`), полностью убрать сетевой IO (`ArchiveAttachments`, `TaskConfirmation`, `AgentTaskReader`) из `DB::transaction()` во всех 4 классах, сделать локальное применение решения учителя идемпотентным и восстанавливаемым при `$receipt->replayed === true`, добавить console sweep `journal:sweep-homework-effects` и покрыть все сценарии в `HomeworkEffectRecoveryTest.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D06` (устранение IO внутри `DB::transaction` и потери локального эффекта на replay).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S04-durable-local-effects.md`: §1–§5 (полный DDL `jrn_homework_effects`, стейт-машина, эталонная реализация `PersistHomeworkDecisionEffect` и `ApplyHomeworkArchiveIntent`, требования к `TenantSqlGuard`, все 4 точки вызова, `console.php`, тестовый контракт и чеклист ревьюера).
- Из `read_scope` и `modify`:
  - `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php` (`L35-156`)
  - `modules/school/Journal/src/Application/HomeworkDecision/HomeworkTeacherDecisionService.php` (`L80-285`)
  - `modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php` (`L1-90`)
  - `modules/school/Journal/src/Application/Homework/ReviewAndReturn.php` (`L1-60`)
  - `modules/school/Journal/src/Application/Homework/RejectAiCheck.php` (`L1-85`)
  - `modules/school/Journal/src/Infrastructure/Clients/Files/HttpFilesArchiveAttachments.php`
  - `modules/school/Journal/src/Application/Ports/Files/ArchiveAttachments.php`
  - `modules/school/Journal/src/JournalServiceProvider.php` (`L121-296`)
  - `modules/school/Journal/routes/console.php` (`L1-35`)

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T11`):

### Разрешено изменять (`modify`)
- `modules/school/Journal/src/Application/HomeworkDecision/HomeworkTeacherDecisionService.php`
- `modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php`
- `modules/school/Journal/src/Application/Homework/ReviewAndReturn.php`
- `modules/school/Journal/src/Application/Homework/RejectAiCheck.php`
- `modules/school/Journal/src/Infrastructure/Clients/Files/HttpFilesArchiveAttachments.php`
- `modules/school/Journal/src/Infrastructure/Unavailable/FilesArchiveAttachments.php`
- `modules/school/Journal/src/Application/Ports/Files/ArchiveAttachments.php`
- `modules/school/Journal/src/JournalServiceProvider.php`
- `modules/school/Journal/routes/console.php`
- `modules/school/Journal/tests/Feature/HomeworkDecision/HomeworkTeacherDecisionJourneyTest.php`
- `modules/school/Journal/tests/Feature/Homework/HomeworkWorkflowTest.php`
- `modules/school/Journal/tests/Support/ScriptedFiles.php`

### Разрешено создавать (`create`)
- `modules/school/Journal/src/Application/HomeworkDecision/PersistHomeworkDecisionEffect.php`
- `modules/school/Journal/src/Application/HomeworkDecision/ApplyHomeworkArchiveIntent.php`
- `modules/school/Journal/database/migrations/2026_11_30_000400_create_jrn_homework_effects.php`
- `modules/school/Journal/tests/Feature/HomeworkDecision/HomeworkEffectRecoveryTest.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T11.json`

### Область чтения (`read_scope`)
- `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php`

### Не трогать / Out-of-Scope
- `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php` (только чтение; тест обязан остаться зелёным без модификации).
- `architecture/manifests/data-ownership.json` и любые файлы из `plan/core-ench/inventory/generated-files.json` (запрещено запускать `workspace manifest --write` в `T11` — метаданные новой таблицы `jrn_homework_effects` передаются через `canonical_metadata_deltas` в барьер `T17`).
- Другие модули сервиса `school` (`SchoolOrg`, `Contingent`, `Timetable`, `Clubs`) и `modules/files/Files/`.
- `HomeworkTeacherDecisionReceipt.php` не входит в `modify` — если необходимо вернуть флаг восстановления `recoveredFromLostCommit`, проверьте его наличие/поля в существующем `HomeworkTeacherDecisionReceipt.php` до правок; если в существующем DTO такого поля нет, НЕ изменяйте файл вне `write_scope` — используйте существующие поля `HomeworkTeacherDecisionReceipt` и зафиксируйте состояние восстановления через таблицу `jrn_homework_effects` и возвращаемое значение `PersistHomeworkDecisionEffect::persist()` (отметив это в `deviations` при необходимости).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать миграцию `2026_11_30_000400_create_jrn_homework_effects.php`
Точно воспроизвести DDL из `S04` §2.1:
- Колонки: `id uuid PK`, `school_id uuid`, `submission_id uuid`, `decision_operation_id uuid`, `decision_kind varchar(32)`, `state varchar(32)`, `mark_id uuid nullable`, `archive_idempotency_key varchar(128) nullable`, `attempt_count integer default 0`, `next_retry_at timestamptz nullable`, `last_error text nullable`, `completed_at timestamptz nullable`, `timestampsTz()`.
- Индексы:
  - `UNIQUE (school_id, decision_operation_id)` (`jrn_homework_effects_school_decision_uniq`)
  - `INDEX (school_id, submission_id)` (`jrn_homework_effects_school_submission_idx`)
  - Частичный индекс `jrn_homework_effects_archive_sweep_idx ON jrn_homework_effects (next_retry_at, id) WHERE state = 'archive_pending'`
- CHECK-ограничения:
  - `decision_kind IN ('feedback_only', 'return_for_revision', 'record_official_mark', 'review_and_return', 'confirm_ai_check')`
  - `state IN ('pending_local', 'mark_recorded', 'archive_pending', 'archive_completed', 'archive_failed')`
  - `attempt_count >= 0`
  - `archive_key_chk`: для `archive_pending`/`archive_completed`/`archive_failed` ключ `archive_idempotency_key IS NOT NULL AND length(trim(archive_idempotency_key)) > 0`.

### Шаг 2. Расширить порт `ArchiveAttachments` и ВСЕ его реализации
1. В `modules/school/Journal/src/Application/Ports/Files/ArchiveAttachments.php`:
   добавить обратно-совместимый опциональный параметр `?string $idempotencyKey = null` в `archive(string $attachableType, string $attachableId, ?string $idempotencyKey = null): void`.
2. В `modules/school/Journal/src/Infrastructure/Clients/Files/HttpFilesArchiveAttachments.php`:
   при `$idempotencyKey !== null` формировать `CallContext` с детерминированным UUIDv5 (`Ramsey\Uuid\Uuid::uuid5(Uuid::NAMESPACE_OID, $idempotencyKey)->toString()`), а не случайным `CallContext::uuid()`, сохраняя существующий `scope` (`['type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => 'archive_attachments.archive']`).
3. **Обязательная совместимость сигнатур PHP:** добавить `?string $idempotencyKey = null` в:
   - `modules/school/Journal/src/Infrastructure/Unavailable/FilesArchiveAttachments.php:13`
   - `modules/school/Journal/tests/Support/ScriptedFiles.php:93` (сохраняя запись/наблюдение переданного `$idempotencyKey` для проверок детерминизма в `HomeworkEffectRecoveryTest`).

### Шаг 3. Создать `ApplyHomeworkArchiveIntent` и `PersistHomeworkDecisionEffect`
1. `modules/school/Journal/src/Application/HomeworkDecision/ApplyHomeworkArchiveIntent.php` (по `S04` §3.2):
   - Константы: `MAX_ATTEMPTS = 12`, `BACKOFF_CAP_SECONDS = 3600`.
   - `dispatchBestEffort(string $effectId): bool`: отказывается при `DB::transactionLevel() > 0`, перехватывает любые `Throwable` и логирует `journal.homework_archive_hint_failed` — **никогда** не пробрасывает исключение поверх уже сохранённой оценки.
   - `sweepSchool(string $schoolId, int $limit = 50): int`: отказывается при `DB::transactionLevel() > 0`, запускается под `TenantContext::runFor(new TenantKey('school', $schoolId), ...)`, выбирает просроченные строки `state = 'archive_pending'` (`next_retry_at IS NULL OR next_retry_at <= now()`) и вызывает `processOne()`.
   - `processOne(string $effectId): bool`:
     - Guard: `if (DB::transactionLevel() > 0) throw new \LogicException(...)`.
     - Фаза 1 (короткая TX): `lockForUpdate()` по `(school_id, id, state = 'archive_pending')`, инкремент `attempt_count` и временный lease `next_retry_at = now()->addSeconds(30)`.
     - Фаза 2 (строго ВНЕ TX): вызов `$this->archives->archive(attachableType: Submission::class, attachableId: (string) $claimed->submission_id, idempotencyKey: (string) $claimed->archive_idempotency_key)`.
     - Фаза 3a (ошибка): **owner-fenced CAS-обновление** с обязательным `->where('attempt_count', (int) $claimed->attempt_count)` в `archive_pending` с Equal Jitter backoff (`base = min(3600, 5 * 2^min(max(attempts - 1, 0), 10))`, `delay = random_int(max(1, intdiv(base, 2)), base)`) либо в `archive_failed` при `attempts >= 12` (`next_retry_at = null`), запись `last_error`. Если затронуто `0` строк — lease был перехвачен другим воркером, тихо вернуть `false` без перезаписи чужого claim!
     - Фаза 3b (успех): **owner-fenced CAS-обновление** с обязательным `->where('attempt_count', (int) $claimed->attempt_count)` в `archive_completed`, `next_retry_at = null`, `last_error = null`, `completed_at = now()`; вернуть `$updated === 1`. (Добавить в `HomeworkEffectRecoveryTest.php` явный тест на истечение 30s lease и запоздалое завершение первого воркера — чужой claim не затирается!)
2. `modules/school/Journal/src/Application/HomeworkDecision/PersistHomeworkDecisionEffect.php` (по `S04` §3.1):
   - Короткая локальная `DB::transaction()` с `lockForUpdate()` на `jrn_submissions` и проверкой `jrn_homework_effects` по `(school_id, decision_operation_id)`.
   - Если строка `jrn_homework_effects` уже существует со `state !== 'pending_local'`, вернуть сохранённый результат без создания дубликата в `jrn_marks` (и при `state === 'archive_pending'` повесить `DB::afterCommit` на `dispatchBestEffort`).
   - Иначе: проверить `JournalPolicy::write`, выполнить FSM-переход (`submission.review_ai` / `submission.review_without_ai`), записать `Mark` (если `$submission->mark_id === null`), обновить `jrn_submissions`, выполнить `submission.return`, вставить/обновить `jrn_homework_effects` (`mark_recorded` или `archive_pending` с детерминированным `archive_idempotency_key = "jrn:archive:{$schoolId}:{$submissionId}:{$decisionOperationId}"`), и при `archive_pending` зарегистрировать `DB::afterCommit(fn () => $this->archiveIntent->dispatchBestEffort($effectId))`.
   - **Обязательная совместимость с `TenantSqlGuard`:** все запросы к `jrn_homework_effects` содержат явный `where('school_id', $schoolId)` и `school_id` в `INSERT`; зарегистрировать `PersistHomeworkDecisionEffect` и `ApplyHomeworkArchiveIntent` в `JournalServiceProvider` (включая `TenantSqlWriteOwnerRegistry`, если требуется для raw `DB::table('jrn_homework_effects')`, проверив реальную работу `TenantSqlGuard` под live PG!).

### Шаг 4. Рефакторинг всех 4 точек вызова (`HomeworkTeacherDecisionService`, `ConfirmAiCheck`, `ReviewAndReturn`, `RejectAiCheck`)
1. **`HomeworkTeacherDecisionService.php`:**
   - В `decideHomeworkOutcome()` (`L176`): **убрать** `&& ! $receipt->replayed`. При `$persistToJournal === true` **всегда** вызывать `PersistHomeworkDecisionEffect::persist(..., isRemoteReplay: $receipt->replayed)`. Убрать прямой вызов `$this->archives->archive(...)` (`L253-256`) из транзакции.
   - В `applyConfirmedActionArtifact()` (`L89`): убрать `&& ! $receipt->replayed`; проверять идемпотентно внутри локальной TX по `submission->ai_feedback['confirmed_operation_id'] === $operationId && $submission->status->value !== 'submitted'`, чтобы падение после удалённого подтверждения артефакта также восстанавливалось на replay.
2. **`ConfirmAiCheck.php` (`L31-84`):**
   - Фаза 1 (вне TX): загрузить `Submission`, `Assignment`, проверить `JournalPolicy::write`, `scaleId !== null`, `status === 'ai_checked'`, `ai_task_id !== null`.
   - Фаза 2 (строго вне TX, `DB::transactionLevel() === 0`): выполнить `isAwaitingConfirmation`, `output` до, `confirmation->confirm`, `output` после и проверку неизменности `$outputAfter === $outputBefore`.
   - Фаза 3 (короткая локальная TX): вызвать `PersistHomeworkDecisionEffect::persist(..., decisionOperationId: Uuid::uuid5(Uuid::NAMESPACE_DNS, "jrn.confirm_ai_check:{$schoolId}:{$submissionId}:{$aiTaskId}")->toString(), decisionKind: 'confirm_ai_check', requiresArchive: true)`.
3. **`ReviewAndReturn.php` (`L27-51`):**
   - Убрать `$this->archives->archive(...)` из `DB::transaction()` (`L49`).
   - Делегировать локальную TX и archive intent в `PersistHomeworkDecisionEffect::persist(..., decisionOperationId: Uuid::uuid5(Uuid::NAMESPACE_DNS, "jrn.review_and_return:{$schoolId}:{$submissionId}:{$submission->attempt}")->toString(), decisionKind: 'review_and_return', requiresArchive: true)`, сохранив валидацию допустимых статусов сдачи.
4. **`RejectAiCheck.php` (`L26-81`):**
   - Вынести чтение `$this->tasks->status()` (`L72`) и `$this->confirmation->reject()` (`L80`) **до** `DB::transaction()` (после предварительного чтения сдачи/задания, проверки `JournalPolicy::write`, проверки `status === 'returned'` и раннего возврата для `teacher_reviewed && ai_task_id === null`).
   - Сохранить точный порядок вызовов `$this->observer->afterStep('task')` (сразу после удалённого reject вне TX), затем внутри короткой `DB::transaction()` под `lockForUpdate()` перепроверить статус сдачи, выполнить FSM-переход + `afterStep('review')` + `ai_task_id = null` + `afterStep('cleared')`.

### Шаг 5. Зарегистрировать сервисы в `JournalServiceProvider.php` и команду в `routes/console.php`
1. В `modules/school/Journal/src/JournalServiceProvider.php`:
   - Зарегистрировать `ApplyHomeworkArchiveIntent` и `PersistHomeworkDecisionEffect`, передать их в `HomeworkTeacherDecisionService`, `ConfirmAiCheck`, `ReviewAndReturn` (сохранив совместимость с DI-конструкторами и `TenantSqlWriteOwnerRegistry` при необходимости).
2. В `modules/school/Journal/routes/console.php`:
   - Добавить Artisan-команду `journal:sweep-homework-effects` и расписание `Schedule::command('journal:sweep-homework-effects')->everyMinute()->withoutOverlapping();` точно по `S04` §3.5.

### Шаг 6. Обновить существующие тесты и создать `HomeworkEffectRecoveryTest.php`
1. В `HomeworkTeacherDecisionJourneyTest.php` и `HomeworkWorkflowTest.php`: при необходимости адаптировать ожидания под отложенную post-commit архивацию (учесть, что `RefreshDatabase` оборачивает тест в транзакцию, в которой `DB::afterCommit` не стреляет до внешнего коммита — см. ловушку #4 в `S04` §5!).
2. Создать `modules/school/Journal/tests/Feature/HomeworkDecision/HomeworkEffectRecoveryTest.php` со всеми 5 обязательными сценариями из `S04` §4:
   - Zero IO inside SQL TX (`DB::transactionLevel() === 0`) для всех 4 путей (`HomeworkTeacherDecisionService`, `ConfirmAiCheck`, `ReviewAndReturn`, `RejectAiCheck`);
   - Lost-commit recovery при `$receipt->replayed === true` (ровно 1 `jrn_marks`, `status === 'returned'`, 1 строка `jrn_homework_effects`);
   - Идемпотентный 3-й повтор с тем же `decisionOperationId` (без дубликата оценки);
   - Сбой `ArchiveAttachments::archive()` в post-commit не откатывает оценку → `archive_pending` (`attempt_count = 1`, `next_retry_at > now()`, `last_error !== null`) → sweep доставляет с тем же `idempotencyKey` → `archive_completed`;
   - Исчерпание 12 попыток → `archive_failed`, `next_retry_at = null`, повторный sweep игнорирует строку, `jrn_marks` нетронута.

### Шаг 7. Зафиксировать `canonical_metadata_deltas` для `T17`
В `plan/core-ench/evidence/T11.json` добавить `canonical_metadata_deltas`:
- `target_barrier: "T17"`, `kind: "migration_and_console_command"`, `reason: "Added school.jrn_homework_effects migration and journal:sweep-homework-effects console command in Journal"`, `commands: ["php tools/bin/workspace manifest --write", "php tools/bin/workspace check"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без изменений:**
  - `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php` (не редактируется; подтверждает `CapabilityUnavailable`, `Mark::count() === 0` и отсутствие AI IO внутри транзакции).
- **Намеренно обновляется (только при необходимости для post-commit модели архивации):**
  - `HomeworkTeacherDecisionJourneyTest.php` и `HomeworkWorkflowTest.php`: проверить, проверяют ли они синхронный вызов `ArchiveAttachments::archive()` внутри `RefreshDatabase` (где `DB::afterCommit` отложен до внешнего коммита) — при необходимости добавить явный вызов `ApplyHomeworkArchiveIntent::sweepSchool()` или перевести соответствующий кейс на проверку через `jrn_homework_effects` + sweep, сохраняя все доменные ассерты по оценкам и статусам сдачи.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T11

tools/bin/suite school Journal integration \
  --filter='HomeworkTeacherDecisionJourneyTest|HomeworkWorkflowTest|HomeworkEffectRecoveryTest|AiAssessmentConfirmContourTest' \
  2>&1 | tee storage/hybrid/modernization/T11/journal-integration.log

php tools/bin/plan-check --verify-diff T11 \
  2>&1 | tee storage/hybrid/modernization/T11/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T11 \
  2>&1 | tee storage/hybrid/modernization/T11/plan-check-evidence.log
```

**Ожидаемые результаты:**
- `journal-integration.log`: `exit 0`, 0 skipped/incomplete, все 4 тест-класса зелёные.
- `plan-check --verify-diff T11` и `--verify-evidence T11`: `exit 0`.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Параметр `?string $idempotencyKey = null` в `ArchiveAttachments::archive()` полностью обратно совместим со всеми существующими вызовами и тест-двойниками.
  - Миграция `jrn_homework_effects` строго аддитивна; существующие строки `jrn_submissions` и `jrn_marks` не изменяются.
  - Если в `jrn_submissions` оценка уже была записана до выкладки `T11`, `PersistHomeworkDecisionEffect` проверяет `$submission->mark_id !== null` и не создаёт дубликат оценки.
- **Безопасный откат:**
  - Перед откатом миграции `down()` необходимо убедиться, что нет незавершённых строк `state = 'archive_pending'` (прогнать `journal:sweep-homework-effects`). Откат PHP-кода не затрагивает уже записанные оценки в `jrn_marks`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T11.json`:

- [ ] Ни один вызов `ArchiveAttachments::archive()`, `TaskConfirmation::confirm()/reject()` и `AgentTaskReader` не выполняется при `DB::transactionLevel() > 0` во всех 4 классах (`HomeworkTeacherDecisionService`, `ConfirmAiCheck`, `ReviewAndReturn`, `RejectAiCheck`).
- [ ] В `HomeworkTeacherDecisionService.php` удалено условие `&& ! $receipt->replayed` (и в `decideHomeworkOutcome`, и в `applyConfirmedActionArtifact`) — тест доказывает восстановление потерянного локального коммита при `$receipt->replayed === true`.
- [ ] Сбой `ArchiveAttachments::archive()` в `DB::afterCommit` не пробрасывает исключение пользователю и не откатывает запись в `jrn_marks` / `jrn_submissions`.
- [ ] В `HomeworkEffectRecoveryTest.php` учтено поведение `DB::afterCommit` под `RefreshDatabase` (используется `CommittedDatabase` либо явная проверка `archive_pending` → `ApplyHomeworkArchiveIntent::sweepSchool()` → `archive_completed`).
- [ ] Повторная попытка архивации через `sweepSchool()` передаёт в `HttpFilesArchiveAttachments::archive()` **тот же** детерминированный `idempotencyKey` (UUIDv5 в `CallContext`).
- [ ] Все SQL-запросы к `jrn_homework_effects` проходят `TenantSqlGuard` без обходов безопасности.
- [ ] `AiAssessmentConfirmContourTest.php` не изменён и полностью зелёный.
- [ ] `plan-check --verify-diff T11` возвращает `exit 0` (ни один файл `GEN` или `data-ownership.json` не затронут).

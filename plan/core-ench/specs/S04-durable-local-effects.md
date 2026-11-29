# S04: Долговременные локальные эффекты Journal и вынос IO за пределы `DB::transaction`

> **Применяется к задачам:** `T11` (основная)
> **Закрытое решение:** `D06` (`plan/core-ench/decisions.md`)
> **Реальные исходники (`6503d7ba6`):**
> - `modules/school/Journal/src/Application/HomeworkDecision/HomeworkTeacherDecisionService.php:89-282`
> - `modules/school/Journal/src/Application/Homework/ConfirmAiCheck.php:31-84`
> - `modules/school/Journal/src/Application/Homework/ReviewAndReturn.php:27-51`
> - `modules/school/Journal/src/Application/Homework/RejectAiCheck.php:26-81`
> - `modules/school/Journal/src/Infrastructure/Clients/Files/HttpFilesArchiveAttachments.php:14-62`
> - `modules/school/Journal/src/Application/Ports/Files/ArchiveAttachments.php:8-16`
> - `modules/school/Journal/src/Domain/Fsm/SubmissionMachine.php:37-109`
> - `modules/school/Journal/src/JournalServiceProvider.php:121-296`
> - `modules/school/Journal/routes/console.php:12-27`
> - `modules/school/Journal/tests/Feature/Contours/AiAssessmentConfirmContourTest.php:35-156`

---

## 1. Инвентаризация дефектов снимка `6503d7ba6`

В модуле `Journal` выявлены **четыре** взаимосвязанных дефекта транзакционной надёжности:

| # | Файл и строка | Дефект | Последствие в продакшене |
|---|---|---|---|
| 1 | `ConfirmAiCheck.php:33-83` (включая `L43, 47, 48, 77, 79`) | Вызовы `AgentTaskReader`, `TaskConfirmation::confirm()` и `ArchiveAttachments::archive()` (L77) выполняются **внутри** `DB::transaction()` под `lockForUpdate()` на `jrn_submissions`. | `WireClient::refuseInsideTransaction()` бросает `wire.in_transaction` при реальном HTTP-клиенте; в тестах с двойниками удерживается row-lock во время сетевого IO. |
| 2 | `ReviewAndReturn.php:29-50` (`L49`) | `$this->archives->archive(...)` вызывается **внутри** `DB::transaction()` сразу после `submission.return`. | Любой HTTP-вызов в `files.archive_attachments.archive` внутри SQL-транзакции падает по `wire.in_transaction` или держит транзакцию и lock во время сети. |
| 3 | `HomeworkTeacherDecisionService.php:177-278` (`L253-256`) | `ArchiveAttachments::archive()` вызывается **внутри** `DB::transaction()` при `decisionKind === 'record_official_mark'`. | Откат всей оценки при сбое `files` после коммита `ai.runs.decide`, либо падение по `wire.in_transaction`. |
| 4 | `HomeworkTeacherDecisionService.php:176` (`if ($persistToJournal && ! $receipt->replayed)`) и `L89` (`if ($persistToSubmission && ! $receipt->replayed)`) | **Скрытый дефект потери локального эффекта на Replay:** если удалённый `ai.runs.decide` успешно зафиксировался, а процесс упал **до** локального коммита в Journal, то на повторе с тем же `decisionOperationId` AI вернёт `$receipt->replayed === true`, и ветка `! $receipt->replayed` **пропустит** запись оценки (`jrn_marks`) и перевод `jrn_submissions` в `returned`! | Навсегда потерянная официальная оценка в Journal при подтверждённом решении в AiCore (split-brain между `ai` и `school`). |

> **Дополнительно (`RejectAiCheck.php:28-63`):** в `RejectAiCheck::reject()` вызовы `$this->tasks->status()` (`L72`) и `$this->confirmation->reject()` (`L80`) также находятся внутри `DB::transaction()`. Их необходимо вынести **до** локальной транзакции (предварительное чтение `submission`/`assignment` и проверка `JournalPolicy::write()` вне TX → удалённый `rejectLinkedTask()` вне TX → короткая локальная TX под `lockForUpdate()` для FSM-перехода и очистки `ai_task_id = null`, сохраняя последовательность вызовов `$this->observer->afterStep('task' | 'review' | 'cleared')`).

---

## 2. Схема БД: `school.jrn_homework_effects`

Новая миграция:
`modules/school/Journal/database/migrations/2026_11_30_000400_create_jrn_homework_effects.php`

### 2.1. Точный DDL (PostgreSQL 16)

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jrn_homework_effects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('submission_id');
            $table->uuid('decision_operation_id');
            $table->string('decision_kind', 32);
            $table->string('state', 32);
            $table->uuid('mark_id')->nullable();
            $table->string('archive_idempotency_key', 128)->nullable();
            $table->integer('attempt_count')->default(0);
            $table->timestampTz('next_retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['school_id', 'decision_operation_id'], 'jrn_homework_effects_school_decision_uniq');
            $table->index(['school_id', 'submission_id'], 'jrn_homework_effects_school_submission_idx');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_decision_kind_chk
                CHECK (decision_kind IN ('feedback_only', 'return_for_revision', 'record_official_mark', 'review_and_return', 'confirm_ai_check'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_state_chk
                CHECK (state IN ('pending_local', 'mark_recorded', 'archive_pending', 'archive_completed', 'archive_failed'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_attempt_count_chk
                CHECK (attempt_count >= 0)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE jrn_homework_effects
                ADD CONSTRAINT jrn_homework_effects_archive_key_chk
                CHECK (
                    (state IN ('archive_pending', 'archive_completed', 'archive_failed') AND archive_idempotency_key IS NOT NULL AND length(trim(archive_idempotency_key)) > 0)
                    OR state IN ('pending_local', 'mark_recorded')
                )
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX jrn_homework_effects_archive_sweep_idx
                ON jrn_homework_effects (next_retry_at, id)
                WHERE state = 'archive_pending'
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_homework_effects');
    }
};
```

> **Не забыть про `architecture/manifests/data-ownership.json`:** если таблица `jrn_homework_effects` добавляется в схему `school`, `tools/bin/db verify` (правило `V1`) потребует её наличия в `data-ownership.json` с `owner_service = "school"`, `owner_module = "Journal"` (или по префиксу `jrn_`). Проверьте `data-ownership.json` в рамках `T11`/`db verify`!

### 2.2. Конечный автомат состояний `jrn_homework_effects.state`

| Состояние | Смысл | Допустимые переходы (CAS по `state`) |
|---|---|---|
| `pending_local` | Черновик/зарезервированный локальный эффект до записи оценки (если создан заранее или для non-mark сценариев). | `→ mark_recorded` (для non-mark или промежуточного шага), `→ archive_pending` (внутри той же локальной TX после записи оценки и возврата сдачи). |
| `mark_recorded` | Локальный эффект в `jrn_submissions` (и `jrn_marks`, если требуется) зафиксирован; архивация вложений не требуется (`feedback_only`, `return_for_revision`). | Терминальное для non-archive решений. |
| `archive_pending` | Оценка в `jrn_marks` и переход `submission.return` зафиксированы в локальной TX; создан durable archive intent с `archive_idempotency_key` и `next_retry_at = now()`. | `→ archive_completed` (при успехе `files.archive_attachments.archive`), `→ archive_pending` (при временном сбое: `attempt_count + 1`, backoff `next_retry_at`), `→ archive_failed` (при исчерпании `MAX_ARCHIVE_ATTEMPTS = 12` или non-retryable 4xx ошибке). |
| `archive_completed` | `ArchiveAttachments::archive()` подтвердил архивацию; выставлен `completed_at = now()`, `last_error = NULL`. | Терминальное. |
| `archive_failed` | Архивация исчерпала попытки или получила постоянный отказ; требует операторского replay (оценка и возврат сдачи при этом **уже сохранены и не откатываются**). | Терминальное (ручной replay переводит обратно в `archive_pending`). |

### 2.3. Детерминированный ключ идемпотентности архивации

- Для `HomeworkTeacherDecisionService`: `archive_idempotency_key = "jrn:archive:{$schoolId}:{$submissionId}:{$decisionOperationId}"`.
- Для `ConfirmAiCheck`: детерминированный `decision_operation_id = Uuid::uuid5(NAMESPACE_DNS, "jrn.confirm_ai_check:{$schoolId}:{$submissionId}:{$aiTaskId}")` (или UUIDv5 от `submission_id + ai_task_id`), а `archive_idempotency_key = "jrn:archive:{$schoolId}:{$submissionId}:{$decisionOperationId}"`.
- Для `ReviewAndReturn`: детерминированный `decision_operation_id = Uuid::uuid5(NAMESPACE_DNS, "jrn.review_and_return:{$schoolId}:{$submissionId}:{$submission->attempt}")`, а `archive_idempotency_key = "jrn:archive:{$schoolId}:{$submissionId}:{$decisionOperationId}"`.

Важно: `HttpFilesArchiveAttachments::archive()` принимает опциональный `idempotencyKey` (или `operationId` в `CallContext`), чтобы повторный вызов архивации при сбое после HTTP-ответа или при sweep передавал **тот же** `operationId` в `WireClient` (детерминированный UUIDv5 из `archive_idempotency_key`, валидный для UUID-проверок Wire!).

---

## 3. Архитектура классов и эталонные PHP-паттерны

### 3.1. `PersistHomeworkDecisionEffect` (новая сущность)

Путь: `modules/school/Journal/src/Application/HomeworkDecision/PersistHomeworkDecisionEffect.php`

Отвечает за **строго локальную, идемпотентную и атомарную** фиксацию эффекта в `DB::transaction()` (никакого сетевого IO внутри!) и регистрацию `DB::afterCommit(...)` хинта для немедленной best-effort архивации.

```php
<?php

declare(strict_types=1);

namespace Journal\Application\HomeworkDecision;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Application\Homework\ResolveSubmissionTerm;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class PersistHomeworkDecisionEffect
{
    public function __construct(
        private JournalPolicy $policy,
        private MarkWriter $marks,
        private StateMachinePort $machine,
        private ResolveSubmissionTerm $terms,
        private ApplyHomeworkArchiveIntent $archiveIntent,
    ) {}

    /**
     * Идемпотентно применяет локальный эффект решения учителя в короткой SQL-транзакции.
     * Вызывается ВСЕГДА при $persistToJournal === true — НЕЗАВИСИМО от $receipt->replayed!
     *
     * @return array{effect_id: string, mark_id: ?string, mark_value: ?string, state: string, recovered: bool}
     */
    public function persist(
        string $schoolId,
        string $submissionId,
        string $actorId,
        ?string $aiTaskId,
        string $decisionOperationId,
        string $decisionKind,
        ?string $markValue,
        ?string $teacherFeedback,
        bool $requiresArchive,
        bool $isRemoteReplay = false,
    ): array {
        $result = DB::transaction(function () use (
            $schoolId,
            $submissionId,
            $actorId,
            $aiTaskId,
            $decisionOperationId,
            $decisionKind,
            $markValue,
            $teacherFeedback,
            $requiresArchive,
            $isRemoteReplay,
        ): array {
            // 1. Сериализуем конкурентные повторы по строке сдачи.
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();

            // 2. Идемпотентная проверка уже записанного эффекта по (school_id, decision_operation_id).
            $existing = DB::table('jrn_homework_effects')
                ->where('school_id', $schoolId)
                ->where('decision_operation_id', $decisionOperationId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->state !== 'pending_local') {
                $existingMarkValue = $existing->mark_id !== null
                    ? Mark::query()->whereKey($existing->mark_id)->value('value')
                    : null;

                return [
                    'effect_id' => (string) $existing->id,
                    'mark_id' => $existing->mark_id !== null ? (string) $existing->mark_id : null,
                    'mark_value' => is_string($existingMarkValue) ? $existingMarkValue : $markValue,
                    'state' => (string) $existing->state,
                    'recovered' => false,
                ];
            }

            // 3. Проверка прав и шкалы оценивания.
            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $subject = $this->policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());

            if ($submission->status->value === 'ai_checked') {
                $this->machine->fire(
                    edge: 'submission.review_ai',
                    subjectType: 'submission',
                    subjectId: $submissionId,
                    actorId: $actorId,
                );
            } elseif ($submission->status->value === 'submitted') {
                $this->machine->fire(
                    edge: 'submission.review_without_ai',
                    subjectType: 'submission',
                    subjectId: $submissionId,
                    actorId: $actorId,
                );
            }

            $markId = null;
            $recordedValue = null;
            $targetState = 'mark_recorded';
            $archiveKey = null;

            if ($decisionKind === 'record_official_mark' || $decisionKind === 'confirm_ai_check' || $decisionKind === 'review_and_return') {
                if ($subject->scaleId === null) {
                    throw new JournalException('Преподаванию не назначена шкала оценивания.');
                }

                // Защита от повторной записи оценки, если submission уже имеет mark_id до создания effect-строки.
                if ($submission->mark_id !== null) {
                    $mark = Mark::query()->findOrFail($submission->mark_id);
                } else {
                    $termId = $this->terms->resolve(assignment: $assignment, submission: $submission);
                    $input = new MarkInput(
                        studentId: $submission->student_id,
                        classSubjectId: $assignment->classSubjectId(),
                        kind: 'homework',
                        value: (string) $markValue,
                        scaleId: $subject->scaleId,
                        classSessionId: $assignment->class_session_id,
                        termId: $termId,
                        comment: $teacherFeedback,
                        assignmentId: $assignment->id,
                        submissionId: $submission->id,
                    );

                    $mark = $aiTaskId !== null
                        ? $this->marks->recordAiConfirmed(input: $input, actorId: $actorId, aiTaskId: $aiTaskId)
                        : $this->marks->record(input: $input, actorId: $actorId);
                }

                $markId = $mark->id;
                $recordedValue = $mark->value;

                Submission::query()->whereKey($submissionId)->update([
                    'mark_id' => $mark->id,
                    'reviewed_by' => $actorId,
                    'reviewed_at' => $submission->reviewed_at ?? now(),
                    'teacher_feedback' => $teacherFeedback,
                ]);

                if ($submission->fresh()?->status->value !== 'returned') {
                    $this->machine->fire(
                        edge: 'submission.return',
                        subjectType: 'submission',
                        subjectId: $submissionId,
                        actorId: $actorId,
                    );
                }

                if ($requiresArchive) {
                    $targetState = 'archive_pending';
                    $archiveKey = "jrn:archive:{$schoolId}:{$submissionId}:{$decisionOperationId}";
                }
            } else {
                Submission::query()->whereKey($submissionId)->update([
                    'reviewed_by' => $actorId,
                    'reviewed_at' => now(),
                    'teacher_feedback' => $teacherFeedback,
                ]);
            }

            // 4. Фиксация durable-строки эффекта в той же локальной SQL-транзакции.
            $now = now();
            if ($existing === null) {
                $effectId = (string) Str::uuid7();
                DB::table('jrn_homework_effects')->insert([
                    'id' => $effectId,
                    'school_id' => $schoolId,
                    'submission_id' => $submissionId,
                    'decision_operation_id' => $decisionOperationId,
                    'decision_kind' => $decisionKind,
                    'state' => $targetState,
                    'mark_id' => $markId,
                    'archive_idempotency_key' => $archiveKey,
                    'attempt_count' => 0,
                    'next_retry_at' => $targetState === 'archive_pending' ? $now : null,
                    'last_error' => null,
                    'completed_at' => $targetState === 'mark_recorded' ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $effectId = (string) $existing->id;
                DB::table('jrn_homework_effects')
                    ->where('id', $effectId)
                    ->where('state', 'pending_local')
                    ->update([
                        'state' => $targetState,
                        'mark_id' => $markId,
                        'archive_idempotency_key' => $archiveKey,
                        'next_retry_at' => $targetState === 'archive_pending' ? $now : null,
                        'completed_at' => $targetState === 'mark_recorded' ? $now : null,
                        'updated_at' => $now,
                    ]);
            }

            // 5. Fast-path post-commit hint: НИКОГДА не ломает уже закоммиченную оценку!
            if ($targetState === 'archive_pending') {
                DB::afterCommit(function () use ($effectId): void {
                    $this->archiveIntent->dispatchBestEffort($effectId);
                });
            }

            return [
                'effect_id' => $effectId,
                'mark_id' => $markId,
                'mark_value' => $recordedValue,
                'state' => $targetState,
                'recovered' => $isRemoteReplay,
            ];
        });

        return $result;
    }
}
```

> **Внимание (`TenantSqlGuard`):** таблица `jrn_homework_effects` имеет колонку `school_id`, поэтому любой `DB::table('jrn_homework_effects')` **обязан**:
> 1. Либо выполняться через Eloquent-модель `HomeworkEffect` (с `BelongsToTenant`), **рекомендуется**, чтобы не добавлять исключения в `TenantSqlGuard`!
> 2. Либо класс `PersistHomeworkDecisionEffect` / `ApplyHomeworkArchiveIntent` должен быть зарегистрирован в `TenantSqlWriteOwnerRegistry` **и** содержать явный `where('school_id', $schoolId)` в каждом `SELECT/UPDATE` и `school_id` в `INSERT`.
> **Лучшая практика:** использовать Eloquent-модель или явный `where('school_id', ...)` + регистрацию `PersistHomeworkDecisionEffect` и `ApplyHomeworkArchiveIntent` в `JournalServiceProvider` (проверьте, что `TenantSqlGuard` пропускает и runtime-вызовы, и console sweep под `TenantKey('school', $schoolId)`!).

---

### 3.2. `ApplyHomeworkArchiveIntent` (post-commit fast hint + console sweep)

Путь: `modules/school/Journal/src/Application/HomeworkDecision/ApplyHomeworkArchiveIntent.php`

```php
<?php

declare(strict_types=1);

namespace Journal\Application\HomeworkDecision;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Domain\Models\Submission;
use Throwable;

final readonly class ApplyHomeworkArchiveIntent
{
    public const int MAX_ATTEMPTS = 12;

    public const int BACKOFF_CAP_SECONDS = 3600;

    public function __construct(
        private ArchiveAttachments $archives,
        private TenantContext $tenant,
    ) {}

    /**
     * Быстрый best-effort dispatch из DB::afterCommit().
     * Строго вне SQL-транзакции; ошибки Files не откатывают и не пробрасываются поверх сохранённой оценки.
     */
    public function dispatchBestEffort(string $effectId): bool
    {
        if (DB::transactionLevel() > 0) {
            return false;
        }

        try {
            return $this->processOne($effectId);
        } catch (Throwable $e) {
            Log::warning('journal.homework_archive_hint_failed', [
                'effect_id' => $effectId,
                'error' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Периодический sweep просроченных archive_pending-интентов для одной школы.
     * Вызывается из `journal:sweep-homework-effects` в Journal/routes/console.php.
     */
    public function sweepSchool(string $schoolId, int $limit = 50): int
    {
        if (DB::transactionLevel() > 0) {
            throw new \LogicException('Sweep archive intents must run outside a SQL transaction.');
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $limit): int {
            $ids = DB::table('jrn_homework_effects')
                ->where('school_id', $schoolId)
                ->where('state', 'archive_pending')
                ->where(function ($q): void {
                    $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
                })
                ->orderBy('next_retry_at')
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id')
                ->all();

            $completed = 0;
            foreach ($ids as $id) {
                if ($this->processOne((string) $id)) {
                    $completed++;
                }
            }

            return $completed;
        });
    }

    /**
     * Выполняет ровно одну попытку архивации по CAS:
     * 1) Короткая TX чтения + резервирования attempt (откладывает next_retry_at на lease 30s).
     * 2) Сетевой вызов ArchiveAttachments::archive() строго ВНЕ SQL-транзакции.
     * 3) Короткая TX CAS-финализации (archive_pending -> archive_completed | archive_pending + backoff | archive_failed).
     */
    public function processOne(string $effectId): bool
    {
        if (DB::transactionLevel() > 0) {
            throw new \LogicException('ArchiveAttachments IO cannot run inside an open SQL transaction.');
        }

        $schoolId = $this->tenant->key()->storedId();
        if ($schoolId === null) {
            throw new \LogicException('Homework archive intent requires an active school tenant context.');
        }

        // Фаза 1: короткая TX — берём временный lease (отодвигаем next_retry_at), чтобы 2 свипера не дублировали IO.
        $claimed = DB::transaction(function () use ($effectId, $schoolId): ?object {
            $row = DB::table('jrn_homework_effects')
                ->where('school_id', $schoolId)
                ->where('id', $effectId)
                ->where('state', 'archive_pending')
                ->where(function ($q): void {
                    $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
                })
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $nextAttempt = ((int) $row->attempt_count) + 1;
            DB::table('jrn_homework_effects')
                ->where('school_id', $schoolId)
                ->where('id', $effectId)
                ->where('state', 'archive_pending')
                ->where('attempt_count', (int) $row->attempt_count)
                ->update([
                    'attempt_count' => $nextAttempt,
                    'next_retry_at' => now()->addSeconds(30),
                    'updated_at' => now(),
                ]);

            $row->attempt_count = $nextAttempt;

            return $row;
        });

        if ($claimed === null) {
            return false;
        }

        // Фаза 2: сетевой вызов строго ВНЕ транзакции с детерминированным ключом идемпотентности.
        try {
            $this->archives->archive(
                attachableType: Submission::class,
                attachableId: (string) $claimed->submission_id,
                idempotencyKey: (string) $claimed->archive_idempotency_key,
            );
        } catch (Throwable $error) {
            // Фаза 3a: CAS-перевод в backoff или archive_failed СТРОГО для текущего владельца попытки (attempt_count).
            $attempts = (int) $claimed->attempt_count;
            $exhausted = $attempts >= self::MAX_ATTEMPTS;
            $base = min(self::BACKOFF_CAP_SECONDS, 5 * (2 ** min(max($attempts - 1, 0), 10)));
            $delay = random_int(max(1, intdiv($base, 2)), $base);

            $updated = DB::table('jrn_homework_effects')
                ->where('school_id', $schoolId)
                ->where('id', $effectId)
                ->where('state', 'archive_pending')
                ->where('attempt_count', $attempts)
                ->update([
                    'state' => $exhausted ? 'archive_failed' : 'archive_pending',
                    'next_retry_at' => $exhausted ? null : now()->addSeconds($delay),
                    'last_error' => mb_substr($error::class.': '.$error->getMessage(), 0, 500),
                    'updated_at' => now(),
                ]);

            // Если $updated === 0 — lease истёк и другой worker уже взял новую попытку (attempt_count вырос); чужой claim не затираем!
            return false;
        }

        // Фаза 3b: CAS-перевод в archive_completed СТРОГО для текущего владельца попытки (attempt_count).
        $updated = DB::table('jrn_homework_effects')
            ->where('school_id', $schoolId)
            ->where('id', $effectId)
            ->where('state', 'archive_pending')
            ->where('attempt_count', (int) $claimed->attempt_count)
            ->update([
                'state' => 'archive_completed',
                'next_retry_at' => null,
                'last_error' => null,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        return $updated === 1;
    }
}
```

### 3.3. Обновление порта `ArchiveAttachments` и ВСЕХ его реализаций (`HttpFilesArchiveAttachments`, `FilesArchiveAttachments`, `ScriptedFiles`)

> **Критично (PHP signature compatibility):** при добавлении `?string $idempotencyKey = null` в интерфейс `ArchiveAttachments::archive()` ОБЯЗАТЕЛЬНО добавить `?string $idempotencyKey = null` во все реализации в `T11.modify`:
> - `modules/school/Journal/src/Infrastructure/Clients/Files/HttpFilesArchiveAttachments.php`
> - `modules/school/Journal/src/Infrastructure/Unavailable/FilesArchiveAttachments.php` (`L13`)
> - `modules/school/Journal/tests/Support/ScriptedFiles.php` (`L93`)

В `ArchiveAttachments.php`:
```php
public function archive(string $attachableType, string $attachableId, ?string $idempotencyKey = null): void;
```
(Параметр `?string $idempotencyKey = null` **обратно совместим** со всеми существующими вызовами и mock/fake реализациями!)

В `HttpFilesArchiveAttachments.php`:
- При переданном `$idempotencyKey !== null` формируется `CallContext` с детерминированным UUIDv5 (`Uuid::uuid5(Uuid::NAMESPACE_OID, $idempotencyKey)->toString()`), а не случайным `CallContext::uuid()`, сохраняя тот же `scope = ['type' => 'school', 'owner' => 'files', 'id' => null, 'purpose' => 'archive_attachments.archive']`.

### 3.4. Исправление всех трёх (и `RejectAiCheck`) точек вызова

1. **`HomeworkTeacherDecisionService::decideHomeworkOutcome()` (`L176-282`):**
   - Удалить условие `&& ! $receipt->replayed`!
   - Заменить на `if ($persistToJournal)`: всегда вызывать `PersistHomeworkDecisionEffect::persist(..., isRemoteReplay: $receipt->replayed)`.
   - Если `$receipt->replayed === true` и локальной строки в `jrn_homework_effects` ещё не было (падение после удалённого `ai.runs.decide`, до локального коммита), `persist()` **восстанавливает** запись в `jrn_marks`, переводит `jrn_submissions` в `returned`, создаёт `archive_pending`, и возвращает `HomeworkTeacherDecisionReceipt` с:
     - `officialMarkRecorded: true`, `officialMarkId: $effect['mark_id']`, `officialMarkValue: $effect['mark_value']`,
     - `replayed: $receipt->replayed`,
     - `recoveredFromLostCommit: $effect['recovered']` (`true` при восстановлении после lost-commit!).
   - Если локальная строка уже существовала (`state !== 'pending_local'`), повторный вызов идемпотентно возвращает сохранённый `mark_id` без дубликата оценки (и при `state === 'archive_pending'` может запустить `dispatchBestEffort()` вне TX!).
   - Аналогично в `applyConfirmedActionArtifact()` (`L89`): убрать `&& ! $receipt->replayed` — проверять идемпотентно по `submission->ai_feedback['confirmed_operation_id'] === $operationId && $submission->status->value !== 'submitted'`, чтобы падение после удалённого подтверждения артефакта тоже восстанавливалось на replay!

2. **`ConfirmAiCheck::confirm()` (`L31-84`):**
   - **Фаза 1 (read-only вне TX):** прочитать `Submission`, `Assignment`, проверить `$this->policy->write(...)`, `scaleId !== null`, `status === 'ai_checked'`, `ai_task_id !== null`.
   - **Фаза 2 (AI IO строго ВНЕ TX):**
     - `if (! $this->tasks->isAwaitingConfirmation(taskId: $aiTaskId))` → `JournalException`.
     - `$outputBefore = $this->tasks->output(taskId: $aiTaskId);`
     - `$this->confirmation->confirm(taskId: $aiTaskId, actorId: $actorId);`
     - `$outputAfter = $this->tasks->output(taskId: $aiTaskId);`
     - `if ($outputAfter !== $outputBefore)` → `JournalException`.
   - **Фаза 3 (короткая локальная TX):** вызвать `PersistHomeworkDecisionEffect::persist(..., decisionKind: 'confirm_ai_check', requiresArchive: true)` — записывает `jrn_marks`, обновляет `jrn_submissions`, переводит FSM (`submission.review_ai` → `submission.return`), вставляет `jrn_homework_effects(state='archive_pending')`, вешает `DB::afterCommit` на `ApplyHomeworkArchiveIntent`.
   - **Обратите внимание на `AiAssessmentConfirmContourTest.php`:** тест вызывает `ConfirmAiCheck::confirm()` с реальным `HttpAgentRuns` (или дефолтным `AiAgentTaskReader` → `CapabilityUnavailable`). Поскольку AI IO теперь происходит **до** `DB::transaction()`, тест по-прежнему получает `CapabilityUnavailable`, `Mark::count() === 0`, и `DB::transactionLevel() === 0` во время AI-вызовов!

3. **`ReviewAndReturn::return()` (`L27-51`):**
   - Убрать `$this->archives->archive(...)` из `DB::transaction()` (`L49`).
   - Делегировать локальную TX и постановку archive intent в `PersistHomeworkDecisionEffect::persist(..., decisionKind: 'review_and_return', requiresArchive: true)` (предварительно проверив, что сдача после `review_without_ai`/`review_ai` находится в `['late', 'teacher_reviewed']`).

4. **`RejectAiCheck::reject()` (`L26-81`):**
   - Вынести чтение `$this->tasks->status()` и вызов `$this->confirmation->reject()` **до** `DB::transaction()`, сохранив все проверки прав (`JournalPolicy::write`), проверку `status === 'returned'` / раннего возврата для `teacher_reviewed && ai_task_id === null`, и вызовы `$this->observer->afterStep('task')` (после `rejectLinkedTask`), затем внутри короткой `DB::transaction()` под `lockForUpdate()` перепроверить статус сдачи, выполнить FSM-переход + `afterStep('review')` + обнуление `ai_task_id` + `afterStep('cleared')`.

### 3.5. Регистрация console sweep в `modules/school/Journal/routes/console.php`

По аналогии с существующей командой `journal:mark-overdue` (`console.php:12-27`):

```php
Artisan::command('journal:sweep-homework-effects', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);
    $sweeper = app(ApplyHomeworkArchiveIntent::class);

    $schoolIds = $tenant->runFor(TenantKey::platform(), function () use ($source): array {
        $all = [];
        $afterId = null;
        do {
            $ids = $source->activeSchoolIds(afterId: $afterId, limit: 100);
            array_push($all, ...$ids);
            $afterId = $ids === [] ? null : $ids[array_key_last($ids)];
        } while (count($ids) === 100);

        return $all;
    });

    foreach ($schoolIds as $schoolId) {
        $sweeper->sweepSchool(schoolId: $schoolId, limit: 50);
    }
})->purpose('Доставить отложенные archive-интенты для проверенных домашних работ');

Schedule::command('journal:sweep-homework-effects')->everyMinute()->withoutOverlapping();
```

---

## 4. Тестовый контракт (`HomeworkEffectRecoveryTest.php`)

Обязательные сценарии в `modules/school/Journal/tests/Feature/HomeworkDecision/HomeworkEffectRecoveryTest.php`:

1. **Zero IO inside SQL TX (все 4 пути):** mock/spy на `ArchiveAttachments`, `TaskConfirmation`, `AgentTaskReader` проверяет `expect(DB::transactionLevel())->toBe(0)` внутри каждого вызова.
2. **Lost-commit recovery при `$receipt->replayed === true`:**
   - Симулируется сбой после удалённого `recordDistinctTeacherHomeworkDecision()` (в Journal ничего не записано).
   - Повторный вызов `decideHomeworkOutcome()` с тем же `decisionOperationId`, где порт возвращает `$receipt->replayed = true`.
   - Ожидание: оценка создана (ровно 1 строка в `jrn_marks`), `jrn_submissions.status === 'returned'`, в `jrn_homework_effects` ровно 1 запись, `$result->officialMarkRecorded === true`, `$result->recoveredFromLostCommit === true`.
3. **Идемпотентный повтор после уже завершённого локального коммита:**
   - Третий вызов с тем же `decisionOperationId` и `replayed = true` → по-прежнему ровно 1 строка в `jrn_marks`, ровно 1 строка в `jrn_homework_effects`, повторная оценка не создаётся.
4. **Сбой `ArchiveAttachments::archive()` в post-commit не откатывает оценку:**
   - Первый вызов `ArchiveAttachments::archive()` бросает `CapabilityUnavailable('...', 'files', 'wire:unavailable:not_applied')`.
   - Оценка в `jrn_marks` и `submission.status === 'returned'` **сохранены**, в `jrn_homework_effects`: `state = 'archive_pending'`, `attempt_count = 1`, `next_retry_at > now()`, `last_error` заполнен.
   - Затем сдвигаем `next_retry_at` в прошлое, включаем успешный `ArchiveAttachments`, запускаем `ApplyHomeworkArchiveIntent::sweepSchool()` → `state = 'archive_completed'`, `completed_at !== null`, `archive()` получил **тот же** `idempotencyKey`.
5. **Исчерпание попыток архивации (`MAX_ATTEMPTS = 12`):**
   - После 12-й неудачи строка переходит в `archive_failed`, `next_retry_at = null`, повторный sweep её не берёт, оценка в `jrn_marks` нетронута.

---

## 5. Чеклист ловушек ревьюера

- [ ] Ни один вызов `ArchiveAttachments::archive()`, `TaskConfirmation::confirm()/reject()`, `AgentTaskReader::*` не происходит при `DB::transactionLevel() > 0`.
- [ ] В `HomeworkTeacherDecisionService.php:176` условие `! $receipt->replayed` удалено — локальный эффект выполняется идемпотентно через `jrn_homework_effects` и при `replayed === true`.
- [ ] Сбой `ArchiveAttachments::archive()` в `DB::afterCommit` **никогда** не пробрасывает исключение пользователю поверх уже зафиксированной оценки и **никогда** не откатывает `jrn_marks`.
- [ ] `DB::afterCommit` в тестах с оборачивающей транзакцией (`RefreshDatabase`) не стреляет до внешнего коммита — в `HomeworkEffectRecoveryTest` используется `CommittedDatabase` (или явный вызов `ApplyHomeworkArchiveIntent::sweepSchool()`), чтобы проверять реальный post-commit и sweep!
- [ ] Все SQL-запросы к `jrn_homework_effects` проходят `TenantSqlGuard` (имеют явный `school_id` или Eloquent `BelongsToTenant`).
- [ ] `AiAssessmentConfirmContourTest`, `HomeworkTeacherDecisionJourneyTest` и `HomeworkWorkflowTest` полностью зелёные.

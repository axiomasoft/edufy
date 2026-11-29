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
                ->where('jrn_homework_effects.school_id', $schoolId)
                ->where('state', 'archive_pending')
                ->whereRaw('coalesce(next_retry_at, ?) <= ?', [now(), now()])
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

        $claimed = DB::transaction(function () use ($effectId, $schoolId): ?object {
            $row = DB::table('jrn_homework_effects')
                ->where('jrn_homework_effects.school_id', $schoolId)
                ->where('id', $effectId)
                ->where('state', 'archive_pending')
                ->whereRaw('coalesce(next_retry_at, ?) <= ?', [now(), now()])
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $nextAttempt = ((int) $row->attempt_count) + 1;
            DB::table('jrn_homework_effects')
                ->where('jrn_homework_effects.school_id', $schoolId)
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

        $owned = DB::table('jrn_homework_effects')
            ->where('jrn_homework_effects.school_id', $schoolId)
            ->where('id', $effectId)
            ->where('state', 'archive_pending')
            ->where('attempt_count', (int) $claimed->attempt_count);

        try {
            $this->archives->archive(
                attachableType: Submission::class,
                attachableId: (string) $claimed->submission_id,
                idempotencyKey: (string) $claimed->archive_idempotency_key,
            );
        } catch (Throwable $error) {
            $attempts = (int) $claimed->attempt_count;
            $exhausted = $attempts >= self::MAX_ATTEMPTS;
            $base = min(self::BACKOFF_CAP_SECONDS, 5 * (2 ** min(max($attempts - 1, 0), 10)));
            $delay = random_int(max(1, intdiv($base, 2)), $base);

            $updated = $owned->update([
                'state' => $exhausted ? 'archive_failed' : 'archive_pending',
                'next_retry_at' => $exhausted ? null : now()->addSeconds($delay),
                'last_error' => mb_substr($error::class.': '.$error->getMessage(), 0, 500),
                'updated_at' => now(),
            ]);

            if ($updated === 1) {
                Log::warning('journal.homework_archive_hint_failed', ['effect_id' => $effectId, 'attempt' => $attempts, 'error' => $error::class]);
            }

            return false;
        }

        $updated = $owned->update([
            'state' => 'archive_completed',
            'next_retry_at' => null,
            'last_error' => null,
            'completed_at' => now(),
            'updated_at' => now(),
        ]);

        return $updated === 1;
    }
}

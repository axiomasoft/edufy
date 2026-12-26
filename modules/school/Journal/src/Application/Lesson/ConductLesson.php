<?php

declare(strict_types=1);

namespace Journal\Application\Lesson;

use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Sessions\SynchronizeSessions;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\JournalException;
use Journal\Contracts\SessionWriteResult;
use Journal\Domain\Events\LessonAmended;
use Journal\Domain\Events\LessonCancelled;
use Journal\Domain\Events\LessonConducted;
use Journal\Domain\Models\ClassSession;

final readonly class ConductLesson implements ClassSessionWriter
{
    public function __construct(private SynchronizeSessions $synchronizer, private JournalPolicy $policy, private JournalEvents $events) {}

    public function synchronize(string $schoolId, string $date, array $candidates): SessionWriteResult
    {
        return $this->synchronizer->synchronize(schoolId: $schoolId, date: $date, candidates: $candidates);
    }

    public function conduct(string $sessionId, string $actorId, string $topic, ?string $notes = null): void
    {
        $this->change(sessionId: $sessionId, actorId: $actorId, operation: 'conduct', topic: $topic, notes: $notes);
    }

    public function amend(string $sessionId, string $actorId, string $topic, ?string $notes = null): void
    {
        $this->change(sessionId: $sessionId, actorId: $actorId, operation: 'amend', topic: $topic, notes: $notes);
    }

    public function cancel(string $sessionId, string $actorId, string $reason): void
    {
        $this->change(sessionId: $sessionId, actorId: $actorId, operation: 'cancel', topic: $reason, notes: null);
    }

    private function change(string $sessionId, string $actorId, string $operation, string $topic, ?string $notes): void
    {
        if (trim($topic) === '' || mb_strlen($topic) > 255) {
            throw new JournalException('Укажите тему или причину отмены длиной до 255 символов.');
        }
        DB::transaction(callback: function () use ($sessionId, $actorId, $operation, $topic, $notes): void {
            $initial = ClassSession::query()->findOrFail($sessionId);
            // Тот же lock и порядок, что у материализации: день школы, затем строка.
            DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['timetable:'.$initial->school_id.':'.$initial->date->toDateString()]);
            $session = ClassSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            $this->policy->write(actorId: $actorId, subjectId: $session->class_subject_id, plannedTeacherId: $session->planned_teacher_id);
            if ($session->status !== ($operation === 'conduct' ? 'planned' : 'held')) {
                throw new JournalException('Переход недоступен для текущего состояния урока.');
            }
            if ($operation === 'cancel') {
                $session->status = 'cancelled';
                $session->notes = $topic;
                $event = LessonCancelled::class;
            } else {
                $session->topic = $topic;
                $session->notes = $notes;
                if ($operation === 'conduct') {
                    $session->status = 'held';
                    $session->conducted_by = $actorId;
                }
                $event = $operation === 'conduct' ? LessonConducted::class : LessonAmended::class;
            }
            $session->save();
            $this->events->publish(class: $event, payload: ['session_id' => $sessionId], actorId: $actorId);
        });
    }
}

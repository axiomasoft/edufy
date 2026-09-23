<?php

declare(strict_types=1);

namespace Clubs\Application\Sessions;

use Clubs\Contracts\ClubAttendanceWriter;
use Clubs\Domain\Enums\ClubAttendanceStatus;
use Clubs\Domain\Events\ClubAttendanceRecorded;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubSession;
use Clubs\Policies\ClubAttendancePolicy;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;

final readonly class MarkAttendance implements ClubAttendanceWriter
{
    public function __construct(private ClubAttendancePolicy $policy, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function mark(string $sessionId, string $studentId, string $status, string $actorId, ?string $comment = null): string
    {
        if (ClubAttendanceStatus::tryFrom($status) === null) {
            throw new LogicException('Статус посещаемости секции невалиден.');
        }

        return DB::transaction(function () use ($sessionId, $studentId, $status, $actorId, $comment): string {
            $session = ClubSession::query()->lockForUpdate()->findOrFail($sessionId);
            if ($session->status->value === 'cancelled') {
                throw new LogicException('Нельзя отмечать посещаемость отменённого занятия.');
            }
            $this->policy->authorize(actorId: $actorId, session: $session, studentId: $studentId);
            $attendance = ClubAttendance::query()->create([
                'session_id' => $sessionId, 'school_id' => $session->school_id, 'student_id' => $studentId,
                'status' => $status, 'comment' => $comment, 'marked_by' => $actorId,
            ]);
            $this->events->publish(new ClubAttendanceRecorded(
                tenant: $this->tenant, registry: $this->registry,
                payload: ['attendance_id' => $this->stringId($attendance->getKey()), 'session_id' => $sessionId, 'student_id' => $studentId],
                actor: ['type' => 'user', 'id' => $actorId],
            ));

            return $this->stringId($attendance->getKey());
        });
    }

    private function stringId(mixed $id): string
    {
        if (! is_string($id)) {
            throw new LogicException('Идентификатор отметки посещаемости невалиден.');
        }

        return $id;
    }
}

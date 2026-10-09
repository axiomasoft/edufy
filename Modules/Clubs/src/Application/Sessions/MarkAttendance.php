<?php

declare(strict_types=1);

namespace Clubs\Application\Sessions;

use Clubs\Infrastructure\Composition\AcademyAdmission;
use Clubs\Contracts\ClubAttendanceWriter;
use Clubs\Domain\Enums\ClubAttendanceStatus;
use Clubs\Domain\Events\ClubAttendanceRecorded;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubSession;
use Clubs\Policies\ClubAttendancePolicy;
use Illuminate\Support\Facades\DB;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MarkAttendance implements ClubAttendanceWriter
{
    public function __construct(private ClubAttendancePolicy|\Closure|null $policy = null, private EventBus|\Closure|null $events = null, private EventRegistry|\Closure|null $registry = null, private TenantContext|\Closure|null $tenant = null) {}

    public function mark(string $sessionId, string $studentId, string $status, string $actorId, ?string $comment = null): string
    {
        if (ClubAttendanceStatus::tryFrom($status) === null) {
            throw new LogicException('Статус посещаемости секции невалиден.');
        }

        AcademyAdmission::require('academy.sessions.attendance');

        return DB::transaction(function () use ($sessionId, $studentId, $status, $actorId, $comment): string {
            $session = ClubSession::query()->lockForUpdate()->findOrFail($sessionId);
            if ($session->status->value === 'cancelled') {
                throw new LogicException('Нельзя отмечать посещаемость отменённого занятия.');
            }
            AcademyAdmission::resolve($this->policy, ClubAttendancePolicy::class)->authorize(actorId: $actorId, session: $session, studentId: $studentId);
            $attendance = ClubAttendance::query()->create([
                'session_id' => $sessionId, 'school_id' => $session->school_id, 'student_id' => $studentId,
                'status' => $status, 'comment' => $comment, 'marked_by' => $actorId,
            ]);
            AcademyAdmission::resolve($this->events, EventBus::class)->publish(new ClubAttendanceRecorded(
                tenant: AcademyAdmission::resolve($this->tenant, TenantContext::class), registry: AcademyAdmission::resolve($this->registry, EventRegistry::class),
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

<?php

declare(strict_types=1);

namespace Clubs\Application\Sessions;

use Clubs\Application\Overlap\LessonOverlapCheck;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSession;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class CreateAdHocSession
{
    public function __construct(
        private TenantContext|\Closure|null $tenant = null,
        private ClubLeadership|\Closure|null $leadership = null,
        private LessonOverlapCheck|\Closure|null $overlaps = null,
        private SchoolReader|\Closure|null $schools = null,
    ) {}

    /** @return array{session_id:string,warnings:list<string>} */
    public function create(string $clubId, string $actorId, string $date, string $startsAt, string $endsAt, ?string $roomId = null): array
    {
        RuntimeOwnerAdmission::requireFor('school.sessions.ad_hoc', 'school');

        return DB::transaction(function () use ($clubId, $actorId, $date, $startsAt, $endsAt, $roomId): array {
            $club = Club::query()->lockForUpdate()->findOrFail($clubId);
            $schoolId = $club->getAttribute('school_id');
            if ($schoolId !== null && ! is_string($schoolId)) {
                throw new LogicException('Секция содержит невалидную школу.');
            }
            $this->assertContext(schoolId: $schoolId);
            if (! RuntimeOwnerAdmission::resolveCollaborator($this->leadership, ClubLeadership::class)->canLead(userId: $actorId, clubId: $clubId)) {
                throw new LogicException('Только допущенный руководитель может добавить точечное занятие.');
            }
            [$starts, $ends] = $this->interval(schoolId: $schoolId, date: $date, startsAt: $startsAt, endsAt: $endsAt);
            $students = $this->activeStudentIds(clubId: $clubId, startsAt: $starts, endsAt: $ends);
            $overlap = RuntimeOwnerAdmission::resolveCollaborator($this->overlaps, LessonOverlapCheck::class)->check(schoolId: $schoolId, studentIds: $students, startsAt: $starts, endsAt: $ends);
            if ($overlap->blocksWrite()) {
                throw new LogicException('Точечное занятие отклонено проверкой пересечения: '.($overlap->reason ?? $overlap->outcome));
            }
            $session = ClubSession::query()->create([
                'club_id' => $clubId,
                'schedule_id' => null,
                'school_id' => $schoolId,
                'date' => $date,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'room_id' => $roomId,
                'status' => 'planned',
            ]);

            return [
                'session_id' => $session->id,
                'warnings' => $overlap->outcome === 'clear' ? [] : [$overlap->outcome.':'.($overlap->reason ?? 'lesson_overlap')],
            ];
        });
    }

    private function assertContext(?string $schoolId): void
    {
        if ($schoolId === null) {
            if (! RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->isPlatform()) {
                throw new LogicException('Внешкольная секция требует платформенный контекст.');
            }

            return;
        }
        if (RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->isPlatform() || RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() !== $schoolId) {
            throw new LogicException('Точечное занятие требует совпадающий школьный контекст.');
        }
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private function interval(?string $schoolId, string $date, string $startsAt, string $endsAt): array
    {
        $platformTimezone = config('app.timezone');
        if (! is_string($platformTimezone)) {
            throw new LogicException('Часовой пояс платформы недоступен.');
        }
        $timezone = new DateTimeZone($platformTimezone);
        if ($schoolId !== null) {
            $school = RuntimeOwnerAdmission::resolveCollaborator($this->schools, SchoolReader::class)->get($schoolId);
            $schoolTimezone = $school?->timezone;
            if (! is_string($schoolTimezone)) {
                throw new LogicException('Часовой пояс школы недоступен.');
            }
            $timezone = new DateTimeZone($schoolTimezone);
        }
        try {
            $starts = new DateTimeImmutable($date.' '.$startsAt, $timezone);
            $ends = new DateTimeImmutable($date.' '.$endsAt, $timezone);
        } catch (\Throwable $exception) {
            throw new LogicException('Интервал точечного занятия невалиден.', previous: $exception);
        }
        if ($starts >= $ends || $starts->format('Y-m-d') !== $date || $ends->format('Y-m-d') !== $date) {
            throw new LogicException('Интервал точечного занятия невалиден.');
        }

        return [$starts, $ends];
    }

    /** @return list<string> */
    private function activeStudentIds(string $clubId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
    {
        $members = fn () => ClubMember::query()->where('club_id', $clubId)->where('status', 'active')->where('joined_at', '<=', $endsAt);

        $studentIds = [];
        foreach ([
            ...$members()->whereNull('left_at')->pluck('student_id')->all(),
            ...$members()->where('left_at', '>', $startsAt)->pluck('student_id')->all(),
        ] as $studentId) {
            if (is_string($studentId)) {
                $studentIds[$studentId] = true;
            }
        }

        return array_keys($studentIds);
    }
}

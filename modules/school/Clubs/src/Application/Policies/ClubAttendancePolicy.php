<?php

declare(strict_types=1);

namespace Clubs\Application\Policies;

use Clubs\Application\Ports\School\SchoolMembershipReader;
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
use LogicException;

final readonly class ClubAttendancePolicy
{
    public function __construct(
        private TenantContext|\Closure|null $tenant = null,
        private ClubLeadership|\Closure|null $leadership = null,
        private SchoolMembershipReader|\Closure|null $memberships = null,
        private SchoolReader|\Closure|null $schools = null,
    ) {}

    public function authorize(string $actorId, ClubSession $session, string $studentId): void
    {
        $clubId = $session->getAttribute('club_id');
        $schoolId = $session->getAttribute('school_id');
        if (! is_string($clubId) || ($schoolId !== null && ! is_string($schoolId))) {
            throw new LogicException('Занятие секции содержит недопустимые идентификаторы.');
        }
        if ($schoolId !== null) {
            RuntimeOwnerAdmission::requireFor('school.sessions.attendance', 'school');
        }
        $club = Club::query()->find($clubId);
        if ($club === null || $club->getAttribute('school_id') !== $schoolId) {
            throw new LogicException('Занятие и секция должны принадлежать одному tenant-контексту.');
        }
        if ($schoolId === null) {
            if (! RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->isPlatform()) {
                throw new LogicException('Внешкольная секция требует платформенный контекст.');
            }
        } elseif (RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->isPlatform() || RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId() !== $schoolId) {
            throw new LogicException('Посещаемость секции требует совпадающий школьный контекст.');
        } else {
            TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        }
        [$startsAt, $endsAt] = $this->sessionInterval($session, $schoolId);
        if (! $this->wasParticipantDuringSession($clubId, $studentId, $startsAt, $endsAt)) {
            throw new LogicException('Посещаемость доступна только участнику секции на интервал занятия.');
        }
        if (RuntimeOwnerAdmission::resolveCollaborator($this->leadership, ClubLeadership::class)->canLead(userId: $actorId, clubId: $clubId)) {
            return;
        }
        if ($schoolId === null) {
            throw new LogicException('Только допущенный руководитель может отмечать внешкольную секцию.');
        }
        $facts = RuntimeOwnerAdmission::resolveCollaborator($this->memberships, SchoolMembershipReader::class)->inSchool(userId: $actorId, schoolId: $schoolId);
        if (array_intersect($facts->positions, ['admin', 'director']) === []) {
            throw new LogicException('Посещаемость секции доступна руководителю или администратору своей школы.');
        }
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private function sessionInterval(ClubSession $session, ?string $schoolId): array
    {
        $date = $session->getAttribute('date');
        $startsAt = $session->getAttribute('starts_at');
        $endsAt = $session->getAttribute('ends_at');
        if (! $date instanceof \DateTimeInterface || ! is_string($startsAt) || ! is_string($endsAt)) {
            throw new LogicException('Занятие секции содержит недопустимый календарный интервал.');
        }
        $day = $date->format('Y-m-d');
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
            $starts = new DateTimeImmutable($day.' '.$startsAt, $timezone);
            $ends = new DateTimeImmutable($day.' '.$endsAt, $timezone);
        } catch (\Throwable $exception) {
            throw new LogicException('Интервал занятия секции невалиден.', previous: $exception);
        }
        if ($starts >= $ends || $starts->format('Y-m-d') !== $day || $ends->format('Y-m-d') !== $day) {
            throw new LogicException('Интервал занятия секции невалиден.');
        }

        return [$starts, $ends];
    }

    private function wasParticipantDuringSession(string $clubId, string $studentId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): bool
    {
        $scoped = fn () => ClubMember::query()
            ->where('club_id', $clubId)
            ->where('student_id', $studentId)
            ->where('joined_at', '<=', $endsAt);

        return $scoped()->whereNull('left_at')->exists()
            || $scoped()->where('left_at', '>', $startsAt)->exists();
    }
}

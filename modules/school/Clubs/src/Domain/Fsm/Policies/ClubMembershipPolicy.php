<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Policies;

use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipObservation;
use Clubs\Domain\Models\Club;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class ClubMembershipPolicy
{
    public function __construct(private ClubLeadership|\Closure|null $leadership = null, private ParentRelationshipReader|\Closure|null $parents = null, private SettingsPort|\Closure|null $settings = null) {}

    /** @param array<string,mixed> $payload */
    public function request(?string $actorId, array $payload): bool
    {
        $observation = app(ClubMembershipObservation::class);
        if ($observation->prepared()) {
            return $observation->policy('club.request', $actorId, [], $payload);
        }
        $this->assertOutsideTransaction();
        if ($actorId === null || ! is_string($payload['student_id'] ?? null)) {
            return false;
        }
        RuntimeOwnerAdmission::requireFor('school.membership.parent_relationship', 'school');
        RuntimeOwnerAdmission::requireFor('school.membership.settings', 'school');
        if (in_array($payload['student_id'], RuntimeOwnerAdmission::resolveCollaborator($this->parents, ParentRelationshipReader::class)->childrenAmong($actorId, [$payload['student_id']]), true)) {
            return true;
        }
        $clubId = $payload['club_id'] ?? null;
        if (! is_string($clubId)) {
            return false;
        }
        $club = Club::query()->whereKey($clubId)->first();
        if (! $club instanceof Club) {
            return false;
        }

        return $actorId === $payload['student_id'] && RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve('clubs.student_self_enroll', $club->school_id === null ? [] : ['school' => $club->school_id]) === true;
    }

    /** @param array<string,mixed> $subject */
    public function leader(?string $actorId, array $subject, array $payload = [], string $edge = 'club.activate'): bool
    {
        $observation = app(ClubMembershipObservation::class);
        if ($observation->prepared()) {
            return $observation->policy($edge, $actorId, $subject, $payload);
        }
        $this->assertOutsideTransaction();

        return $actorId !== null && is_string($subject['club_id'] ?? null) && RuntimeOwnerAdmission::resolveCollaborator($this->leadership, ClubLeadership::class)->canLead($actorId, $subject['club_id']);
    }

    /** @param array<string,mixed> $subject */
    public function applicant(?string $actorId, array $subject, array $payload = [], string $edge = 'club.withdraw'): bool
    {
        $observation = app(ClubMembershipObservation::class);
        if ($observation->prepared()) {
            return $observation->policy($edge, $actorId, $subject, $payload);
        }
        $this->assertOutsideTransaction();
        $studentId = $subject['student_id'] ?? null;
        if (! is_string($studentId) || $actorId === null) {
            return false;
        }
        if ($actorId === $studentId) {
            return true;
        }
        RuntimeOwnerAdmission::requireFor('school.membership.parent_relationship', 'school');

        return in_array($studentId, RuntimeOwnerAdmission::resolveCollaborator($this->parents, ParentRelationshipReader::class)->childrenAmong($actorId, [$studentId]), true);
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Membership owner observation requires no caller transaction.');
        }
    }
}

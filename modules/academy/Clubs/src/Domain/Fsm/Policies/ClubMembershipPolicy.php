<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Policies;

use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Infrastructure\Composition\AcademyAdmission;

final readonly class ClubMembershipPolicy
{
    public function __construct(private ClubLeadership|\Closure|null $leadership = null, private ParentRelationshipReader|\Closure|null $parents = null, private SettingsPort|\Closure|null $settings = null) {}

    /** @param array<string,mixed> $payload */
    public function request(?string $actorId, array $payload): bool
    {
        if ($actorId === null || ! is_string($payload['student_id'] ?? null)) {
            return false;
        }
        AcademyAdmission::require('academy.membership.parent_relationship');
        AcademyAdmission::require('academy.membership.settings');
        if (in_array($payload['student_id'], AcademyAdmission::resolve($this->parents, ParentRelationshipReader::class)->childrenAmong($actorId, [$payload['student_id']]), true)) {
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

        return $actorId === $payload['student_id'] && AcademyAdmission::resolve($this->settings, SettingsPort::class)->resolve('clubs.student_self_enroll', $club->school_id === null ? [] : ['school' => $club->school_id]) === true;
    }

    /** @param array<string,mixed> $subject */
    public function leader(?string $actorId, array $subject): bool
    {
        return $actorId !== null && is_string($subject['club_id'] ?? null) && AcademyAdmission::resolve($this->leadership, ClubLeadership::class)->canLead($actorId, $subject['club_id']);
    }

    /** @param array<string,mixed> $subject */
    public function applicant(?string $actorId, array $subject): bool
    {
        $studentId = $subject['student_id'] ?? null;
        if (! is_string($studentId)) {
            return false;
        }

        if ($actorId === null) {
            return false;
        }
        if ($actorId === $studentId) {
            return true;
        }
        AcademyAdmission::require('academy.membership.parent_relationship');

        return in_array($studentId, AcademyAdmission::resolve($this->parents, ParentRelationshipReader::class)->childrenAmong($actorId, [$studentId]), true);
    }
}

<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Policies;

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Identity\Contracts\ParentRelationshipReader;
use Platform\Contracts\SettingsPort;

final readonly class ClubMembershipPolicy
{
    public function __construct(private ClubLeadership $leadership, private ParentRelationshipReader $parents, private SettingsPort $settings) {}

    /** @param array<string,mixed> $payload */
    public function request(?string $actorId, array $payload): bool
    {
        if ($actorId === null || ! is_string($payload['student_id'] ?? null)) {
            return false;
        }
        if (in_array($payload['student_id'], $this->parents->childrenAmong($actorId, [$payload['student_id']]), true)) {
            return true;
        }
        $club = Club::query()->find($payload['club_id'] ?? null);

        return $actorId === $payload['student_id'] && $club !== null && $this->settings->resolve('clubs.student_self_enroll', $club->school_id === null ? [] : ['school' => $club->school_id]) === true;
    }

    /** @param array<string,mixed> $subject */
    public function leader(?string $actorId, array $subject): bool
    {
        return $actorId !== null && is_string($subject['club_id'] ?? null) && $this->leadership->canLead($actorId, $subject['club_id']);
    }

    /** @param array<string,mixed> $subject */
    public function applicant(?string $actorId, array $subject): bool
    {
        return $actorId !== null && ($actorId === ($subject['student_id'] ?? null) || in_array($subject['student_id'] ?? null, $this->parents->childrenAmong($actorId, [(string) ($subject['student_id'] ?? '')]), true));
    }
}

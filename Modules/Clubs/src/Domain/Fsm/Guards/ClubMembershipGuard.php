<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Guards;

use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Predicates\IsMinorStudent;
use Identity\Contracts\ParentRelationshipReader;
use Platform\Contracts\SettingsPort;
use Throwable;

final readonly class ClubMembershipGuard
{
    public function __construct(private SettingsPort $settings, private ParentRelationshipReader $parents, private IsMinorStudent $minor) {}

    /** @param array<string,mixed> $payload */
    public function request(array $payload): bool
    {
        $clubId = $payload['club_id'] ?? null;
        $studentId = $payload['student_id'] ?? null;
        if (! is_string($clubId) || ! is_string($studentId) || ! Club::query()->whereKey($clubId)->where('is_active', true)->exists()) {
            return false;
        }

        return ! ClubMember::query()->where('club_id', $clubId)->where('student_id', $studentId)->whereIn('status', ['pending', 'active'])->exists();
    }

    public function invokedByMembershipService(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === ClubMembershipWriter::class) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $subject */
    public function activate(array $subject): bool
    {
        $clubId = $subject['club_id'] ?? null;
        if (! is_string($clubId)) {
            return false;
        }
        $club = Club::query()->whereKey($clubId)->lockForUpdate()->first();
        if ($club === null || ! $club->is_active) {
            return false;
        }
        $schoolId = $club->school_id;
        if ($club->capacity !== null && ClubMember::query()->where('club_id', $club->id)->where('status', 'active')->count() >= $club->capacity) {
            return false;
        }
        try {
            $requiresApproval = $this->settings->resolve('clubs.enrollment_parent_approval', $schoolId === null ? [] : ['school' => $schoolId]) === true;
        } catch (Throwable) {
            return false;
        }
        $studentId = $subject['student_id'] ?? null;
        if (! is_string($studentId)) {
            return false;
        }
        if (! $requiresApproval || ! ($this->minor)($studentId)) {
            return true;
        }
        $parentIds = $this->parents->parentsForStudents([$studentId])[$studentId] ?? [];

        return in_array($subject['created_by'] ?? null, $parentIds, true)
            || ($subject['parent_approved_at'] ?? null) !== null && in_array($subject['parent_approved_by'] ?? null, $parentIds, true);
    }
}

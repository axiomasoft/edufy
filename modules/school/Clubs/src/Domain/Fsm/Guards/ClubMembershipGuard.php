<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Guards;

use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubMembershipObservation;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Predicates\IsMinorStudent;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

final readonly class ClubMembershipGuard
{
    public function __construct(private SettingsPort|\Closure|null $settings = null, private ParentRelationshipReader|\Closure|null $parents = null, private IsMinorStudent|\Closure|null $minor = null) {}

    /** @param array<string,mixed> $payload */
    public function request(array $payload): bool
    {
        $clubId = $payload['club_id'] ?? null;
        $studentId = $payload['student_id'] ?? null;
        if (! is_string($clubId) || ! is_string($studentId) || ! Club::query()->whereKey($clubId)->where('is_active', true)->exists()) {
            return false;
        }

        $observation = app(ClubMembershipObservation::class);

        return (! $observation->prepared() || $observation->guard('club.request', [], $payload))
            && ! ClubMember::query()->where('club_id', $clubId)->where('student_id', $studentId)->whereIn('status', ['pending', 'active'])->exists();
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
    public function activate(array $subject, array $payload = []): bool
    {
        $observation = app(ClubMembershipObservation::class);
        // The standalone predicate prepares the writer's observation. In the FSM, only that observation is read.
        if (! $observation->prepared() && DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Membership owner observation requires no caller transaction.');
        }
        $clubId = $subject['club_id'] ?? null;
        if (! is_string($clubId)) {
            return false;
        }
        RuntimeOwnerAdmission::requireFor('school.membership.settings', 'school');
        RuntimeOwnerAdmission::requireFor('school.membership.parent_relationship', 'school');
        $query = Club::query()->whereKey($clubId);
        $club = ($observation->prepared() ? $query->lockForUpdate() : $query)->first();
        if ($club === null || ! $club->is_active) {
            return false;
        }
        if ($club->capacity !== null && ClubMember::query()->where('club_id', $club->id)->where('status', 'active')->count() >= $club->capacity) {
            return false;
        }

        if ($observation->prepared()) {
            return $observation->guard('club.activate', $subject, $payload);
        }
        try {
            $requiresApproval = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve('clubs.enrollment_parent_approval', $club->school_id === null ? [] : ['school' => $club->school_id]) === true;
        } catch (CapabilityUnavailable $exception) {
            throw $exception;
        } catch (Throwable) {
            return false;
        }
        $studentId = $subject['student_id'] ?? null;
        if (! is_string($studentId)) {
            return false;
        }
        if (! $requiresApproval || ! (RuntimeOwnerAdmission::resolveCollaborator($this->minor, IsMinorStudent::class))($studentId)) {
            return true;
        }
        $parentIds = RuntimeOwnerAdmission::resolveCollaborator($this->parents, ParentRelationshipReader::class)->parentsForStudents([$studentId])[$studentId] ?? [];

        return in_array($subject['created_by'] ?? null, $parentIds, true)
            || ($subject['parent_approved_at'] ?? null) !== null && in_array($subject['parent_approved_by'] ?? null, $parentIds, true);
    }
}

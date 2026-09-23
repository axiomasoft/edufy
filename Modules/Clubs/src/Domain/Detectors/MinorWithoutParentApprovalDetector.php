<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class MinorWithoutParentApprovalDetector
{
    public function __construct(
        private SettingsPort $settings,
        private TenantContext $tenant,
    ) {}

    /** @return list<string> */
    public function memberIds(): array
    {
        $cutoff = now()->subYears(18)->toDateString();
        $ids = array_values(array_unique([
            ...$this->unapprovedMinorIds(birthDate: null),
            ...$this->unapprovedMinorIds(birthDate: $cutoff),
        ]));
        sort($ids);

        return $ids;
    }

    /** @return list<string> */
    private function unapprovedMinorIds(?string $birthDate): array
    {
        $query = $this->unapprovedMembers();
        if ($birthDate === null) {
            $query->whereNull('student.birth_date');
        } else {
            $query->where('student.birth_date', '>', $birthDate);
        }

        $ids = [];
        $enabledBySchool = [];
        foreach ($query->orderBy('membership.id')->get([
            'membership.id as membership_id',
            'membership.school_id as membership_school_id',
            'club.school_id as club_school_id',
        ]) as $row) {
            $schoolId = is_string($row->membership_school_id) ? $row->membership_school_id : (is_string($row->club_school_id) ? $row->club_school_id : null);
            $cacheKey = $schoolId ?? '';
            if (! array_key_exists($cacheKey, $enabledBySchool)) {
                $enabledBySchool[$cacheKey] = $this->parentApprovalEnabled(schoolId: $schoolId);
            }
            if ($enabledBySchool[$cacheKey] && is_string($row->membership_id)) {
                $ids[] = $row->membership_id;
            }
        }

        return ModelSnapshot::stringList($ids);
    }

    private function unapprovedMembers(): Builder
    {
        return DB::table('org_club_members as membership')
            ->join('org_clubs as club', 'club.id', '=', 'membership.club_id')
            ->join('users as student', 'student.id', '=', 'membership.student_id')
            ->where('membership.status', 'active')
            ->whereNull('membership.parent_approved_at');
    }

    private function parentApprovalEnabled(?string $schoolId): bool
    {
        $resolve = fn (): mixed => $this->settings->resolve(
            key: 'clubs.enrollment_parent_approval',
            scopeIds: $schoolId === null ? [] : ['school' => $schoolId],
        );

        return $schoolId === null
            ? $this->tenant->runPlatform(operation: $resolve) === true
            : $this->tenant->runForSchool(schoolId: $schoolId, operation: $resolve) === true;
    }
}

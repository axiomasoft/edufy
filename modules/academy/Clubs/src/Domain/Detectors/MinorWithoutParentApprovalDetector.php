<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class MinorWithoutParentApprovalDetector
{
    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {}

    /** @return list<string> */
    public function memberIds(): array
    {
        AcademyAdmission::require('academy.detectors.parent_age');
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
        $resolve = fn (): mixed => AcademyAdmission::resolve($this->settings, SettingsPort::class)->resolve(
            key: 'clubs.enrollment_parent_approval',
            scopeIds: $schoolId === null ? [] : ['school' => $schoolId],
        );

        return $schoolId === null
            ? AcademyAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), operation: $resolve) === true
            : AcademyAdmission::resolve($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), $resolve) === true;
    }
}

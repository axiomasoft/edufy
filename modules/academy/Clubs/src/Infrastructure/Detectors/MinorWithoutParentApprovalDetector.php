<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Detectors;

use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * C3.1: active memberships of minors without a recorded parent approval where the scope requires one. The minor flag
 * is an identity-owned fact read through identity.student_age_reader.is_minor (no identity SQL); an unknown age
 * counts as minor. An unavailable identity fails the run (CapabilityUnavailable), never reports "no rows".
 */
final readonly class MinorWithoutParentApprovalDetector
{
    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private StudentAgeReader|\Closure|null $ages = null,
    ) {}

    /** @return list<string> */
    public function memberIds(): array
    {
        AcademyAdmission::require('academy.detectors.parent_age');
        $ids = [];
        $enabled = [];
        $minor = [];
        foreach (DB::table('org_club_members')
            ->join('org_clubs', 'org_clubs.id', '=', 'org_club_members.club_id')
            ->where('org_club_members.status', 'active')
            ->whereNull('org_club_members.parent_approved_at')
            ->orderBy('org_club_members.id')
            ->get(['org_club_members.id as membership_id', 'org_club_members.student_id', 'org_club_members.school_id as membership_school_id', 'org_clubs.school_id as club_school_id']) as $row) {
            if (! is_string($row->membership_id) || ! is_string($row->student_id)) {
                continue;
            }
            $schoolId = is_string($row->membership_school_id) ? $row->membership_school_id : (is_string($row->club_school_id) ? $row->club_school_id : null);
            $enabled[$schoolId ?? ''] ??= $this->parentApprovalEnabled($schoolId);
            if (! $enabled[$schoolId ?? '']) {
                continue;
            }
            $minor[$row->student_id] ??= AcademyAdmission::resolve($this->ages, StudentAgeReader::class)->isMinor($row->student_id) !== false;
            if ($minor[$row->student_id]) {
                $ids[] = $row->membership_id;
            }
        }

        return ModelSnapshot::stringList($ids);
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

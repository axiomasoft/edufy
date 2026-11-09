<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Detectors;

use Clubs\Application\Ports\School\SchoolParticipants;
use Clubs\Domain\Models\ClubMember;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * Active school-club memberships whose student is no longer a participant of that school. The participant set
 * comes from the local Contingent participant reader (school owns enrollment); no foreign table is read. A school that cannot answer
 * fails the run (CapabilityUnavailable) instead of reporting every member as an orphan.
 */
final readonly class OrphanSchoolMembershipDetector
{
    public function __construct(
        private SchoolParticipants|\Closure|null $participants = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {}

    /** @return list<string> */
    public function memberIds(): array
    {
        SchoolAdmission::require('school.detectors.school_enrollment');
        $orphans = [];
        // Read-only detector frame (ClubsTenantSqlExemption): the school list spans tenants; members are read per school.
        $schools = DB::table('org_club_members')->where('org_club_members.status', 'active')->whereNotNull('org_club_members.school_id')
            ->distinct()->orderBy('org_club_members.school_id')->pluck('org_club_members.school_id')->all();
        $tenant = SchoolAdmission::resolve($this->tenant, TenantContext::class);
        foreach ($schools as $schoolId) {
            $schoolId = (string) $schoolId;
            $enrolled = $this->participantsOf($schoolId);
            $rows = $tenant->runFor(new TenantKey('school', $schoolId), fn (): array => ClubMember::query()
                ->where((new ClubMember)->qualifyColumn('status'), 'active')
                ->where((new ClubMember)->qualifyColumn('school_id'), $schoolId)
                ->pluck((new ClubMember)->qualifyColumn('student_id'), (new ClubMember)->qualifyColumn('id'))->all());
            foreach ($rows as $id => $studentId) {
                if (! isset($enrolled[(string) $studentId])) {
                    $orphans[] = (string) $id;
                }
            }
        }
        sort($orphans, SORT_STRING);

        return $orphans;
    }

    /** @return array<string, true> */
    private function participantsOf(string $schoolId): array
    {
        $port = SchoolAdmission::resolve($this->participants, SchoolParticipants::class);
        $set = [];
        $cursor = null;
        do {
            $page = $port->page($schoolId, $cursor);
            foreach ($page['ids'] as $id) {
                $set[$id] = true;
            }
            $cursor = $page['next'];
        } while ($cursor !== null);

        return $set;
    }
}

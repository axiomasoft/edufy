<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Detectors;

use Clubs\Application\Ports\School\SchoolParticipants;
use Clubs\Domain\Models\ClubMember;
use Clubs\Infrastructure\Composition\AcademyAdmission;

/**
 * Active school-club memberships whose student is no longer a participant of that school. C3.1: the participant set
 * comes from school.participants.read (school owns enrollment); no foreign table is read. A school that cannot answer
 * fails the run (CapabilityUnavailable) instead of reporting every member as an orphan.
 */
final readonly class OrphanSchoolMembershipDetector
{
    public function __construct(private SchoolParticipants|\Closure|null $participants = null) {}

    /** @return list<string> */
    public function memberIds(): array
    {
        AcademyAdmission::require('academy.detectors.school_enrollment');
        $member = new ClubMember;
        $orphans = [];
        $schools = ClubMember::query()->where($member->qualifyColumn('status'), 'active')->whereNotNull($member->qualifyColumn('school_id'))
            ->distinct()->orderBy($member->qualifyColumn('school_id'))->pluck($member->qualifyColumn('school_id'))->all();
        foreach ($schools as $schoolId) {
            $enrolled = $this->participantsOf((string) $schoolId);
            foreach (ClubMember::query()->where($member->qualifyColumn('status'), 'active')->where($member->qualifyColumn('school_id'), $schoolId)
                ->get([$member->qualifyColumn('id'), $member->qualifyColumn('student_id')]) as $row) {
                if (! isset($enrolled[(string) $row->student_id])) {
                    $orphans[] = (string) $row->getKey();
                }
            }
        }
        sort($orphans, SORT_STRING);

        return $orphans;
    }

    /** @return array<string, true> */
    private function participantsOf(string $schoolId): array
    {
        $port = AcademyAdmission::resolve($this->participants, SchoolParticipants::class);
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

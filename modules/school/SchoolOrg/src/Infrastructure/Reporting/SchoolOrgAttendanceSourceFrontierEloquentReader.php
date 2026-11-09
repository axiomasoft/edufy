<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Application\Reports\ContextSnapshotUnavailable;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;

final readonly class SchoolOrgAttendanceSourceFrontierEloquentReader implements SchoolOrgAttendanceSourceFrontierReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private ClassTermGroupMembershipIntervalsReader $memberships,
        private AttendanceGroupMembershipReadAdmission $admission,
        private ReportingCapture $capture,
        private AttendanceSourceFrontierContract $frontierContract,
    ) {}

    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedMembershipRevision = null,
        ?string $expectedTeachingRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedFrontierRevision: $expectedFrontierRevision,
            expectedMembershipRevision: $expectedMembershipRevision,
            expectedTeachingRevision: $expectedTeachingRevision,
            rowLimit: $rowLimit,
            requireComplete: false,
        );
    }

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedMembershipRevision = null,
        ?string $expectedTeachingRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedFrontierRevision: $expectedFrontierRevision,
            expectedMembershipRevision: $expectedMembershipRevision,
            expectedTeachingRevision: $expectedTeachingRevision,
            rowLimit: $rowLimit,
            requireComplete: true,
        );
    }

    private function collect(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision,
        ?string $expectedMembershipRevision,
        ?string $expectedTeachingRevision,
        int $rowLimit,
        bool $requireComplete,
    ): AttendanceSourceFrontier {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded SchoolOrg frontier scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('SchoolOrg source frontier requires its own PostgreSQL transaction.');
        }
        try {
            $context = $this->contexts->read($context->selection, $context->revision);
            $this->admission->assertCurrent($actorId, $context);
            $memberships = $this->memberships->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $expectedMembershipRevision,
                expectedTeachingRevision: $expectedTeachingRevision,
                rowLimit: $rowLimit,
            );
            $cut = $this->capture->capture();
            $afterMemberships = $this->memberships->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $memberships->revision,
                expectedTeachingRevision: $memberships->teaching->revision,
                rowLimit: $rowLimit,
            );
            $afterCut = $this->capture->capture();
            if (! $cut->equals($afterCut) || $afterMemberships->revision !== $memberships->revision) {
                throw new AttendanceSourceFrontierUnavailable('schoolorg_source_frontier_concurrent_change');
            }
        } catch (ContextSnapshotUnavailable|GroupMembershipIntervalsUnavailable $error) {
            throw new AttendanceSourceFrontierUnavailable($error->getMessage());
        }

        $startsOn = $context->facts['term']['starts_on'];
        $endsOn = $context->facts['term']['ends_on'];
        $teaching = $memberships->teaching;

        $defaultedJoinCandidates = [];
        foreach ($memberships->intervals as $interval) {
            $createdDate = substr((string) $interval['created_at'], 0, 10);
            if ($interval['joined_at'] > $startsOn && $interval['joined_at'] === $createdDate) {
                $defaultedJoinCandidates[] = $interval['id'];
            }
        }
        sort($defaultedJoinCandidates, SORT_STRING);

        $unresolvedCrossClassGroupIds = [];
        foreach ($teaching->groups as $group) {
            if ($group['class_id'] === null) {
                $unresolvedCrossClassGroupIds[] = $group['id'];
            }
        }
        sort($unresolvedCrossClassGroupIds, SORT_STRING);

        $unresolvedCrossClassSubjectIds = [];
        foreach ($teaching->audiences() as $subjectId => $audience) {
            if ($audience['applicability'] === 'unresolved_cross_class_group') {
                $unresolvedCrossClassSubjectIds[] = $subjectId;
            }
        }
        sort($unresolvedCrossClassSubjectIds, SORT_STRING);

        $evidence = [
            'calendar_day_count' => count($context->facts['calendar'] ?? $context->facts['calendar_days'] ?? []),
            'context_revision' => $context->revision,
            'defaulted_join_date_candidate_ids' => $defaultedJoinCandidates,
            'group_count' => count($teaching->groups),
            'membership_interval_count' => count($memberships->intervals),
            'membership_revision' => $memberships->revision,
            'subject_count' => count($teaching->subjects),
            'teaching_revision' => $teaching->revision,
            'unresolved_cross_class_group_ids' => $unresolvedCrossClassGroupIds,
            'unresolved_cross_class_subject_ids' => $unresolvedCrossClassSubjectIds,
        ];

        $decision = $this->frontierContract->qualifySchoolOrg(
            actorId: $actorId,
            context: $context,
            teaching: $teaching,
            memberships: $memberships,
            captureCut: $cut,
            evidence: $evidence,
            requireComplete: $requireComplete,
        );
        if ($requireComplete && ($decision->completeness !== 'complete' || $decision->validity !== 'current')) {
            throw new AttendanceSourceFrontierUnavailable($decision->gaps[0] ?? $decision->missingInput ?? 'schoolorg_source_frontier_incomplete');
        }

        $frontier = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'SchoolOrg',
            existingPort: 'ClassTermContextReader.read; ClassTermGroupMembershipIntervalsReader.read; SchoolOrgAttendanceSourceFrontierReader.observe',
            unit: 'context',
            startsOn: $startsOn,
            endsOn: $endsOn,
            contextRevision: $context->revision,
            sourceRevision: $memberships->revision,
            captureCut: $cut,
            completeness: $decision->completeness,
            validity: $decision->validity,
            checkpoint: $decision->checkpoint,
            missingInput: $decision->missingInput,
            gaps: $decision->gaps,
            evidence: $evidence,
            observedAt: $memberships->observedAt,
            fetchedAt: $this->instant('now'),
        );
        if ($expectedFrontierRevision !== null && ! hash_equals($expectedFrontierRevision, $frontier->revision)) {
            throw new AttendanceSourceFrontierUnavailable('schoolorg_source_frontier_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $frontier;
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}

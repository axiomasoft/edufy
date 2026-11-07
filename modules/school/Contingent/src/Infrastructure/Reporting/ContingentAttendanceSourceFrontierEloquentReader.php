<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Reporting;

use Contingent\Contracts\ClassRosterIntervalsReader;
use Contingent\Contracts\RosterIntervalsUnavailable;
use Contingent\Domain\Models\EnrollmentLeave;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\ReportingCapture;

final readonly class ContingentAttendanceSourceFrontierEloquentReader implements ContingentAttendanceSourceFrontierReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private ClassRosterIntervalsReader $rosterReader,
        private AttendanceRosterReadAdmission $admission,
        private ReportingCapture $capture,
        private AttendanceSourceFrontierContract $frontierContract,
    ) {}

    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedRosterRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedFrontierRevision: $expectedFrontierRevision,
            expectedRosterRevision: $expectedRosterRevision,
            rowLimit: $rowLimit,
            requireComplete: false,
        );
    }

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision = null,
        ?string $expectedRosterRevision = null,
        int $rowLimit = 10000,
    ): AttendanceSourceFrontier {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedFrontierRevision: $expectedFrontierRevision,
            expectedRosterRevision: $expectedRosterRevision,
            rowLimit: $rowLimit,
            requireComplete: true,
        );
    }

    private function collect(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedFrontierRevision,
        ?string $expectedRosterRevision,
        int $rowLimit,
        bool $requireComplete,
    ): AttendanceSourceFrontier {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded Contingent frontier scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Contingent source frontier requires its own PostgreSQL transaction.');
        }
        $context = $this->contexts->read($context->selection, $context->revision);
        $this->admission->assertCurrent($actorId, $context);
        $startsOn = $context->facts['term']['starts_on'];
        $endsOn = $context->facts['term']['ends_on'];

        try {
            $roster = $this->rosterReader->read($context, $actorId, $expectedRosterRevision, $rowLimit);
            $cut = $this->capture->capture();
            $schoolEnrollmentIds = array_values(array_unique(array_column($roster->intervals, 'school_enrollment_id')));
            sort($schoolEnrollmentIds, SORT_STRING);

            $leaves = $db->transaction(function () use ($db, $context, $schoolEnrollmentIds, $startsOn, $endsOn, $rowLimit): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $collected = [];
                foreach (array_chunk($schoolEnrollmentIds, 200) as $batch) {
                    $base = EnrollmentLeave::query()->useWritePdo()
                        ->where('school_id', $context->selection->schoolId)
                        ->whereIn('enrollment_id', $batch)
                        ->where('starts_at', '<=', $endsOn)
                        ->select(['id', 'enrollment_id', 'school_id', 'starts_at', 'planned_until', 'ended_at', 'reason', 'created_at', 'updated_at']);
                    foreach ([(clone $base)->whereNull('ended_at'), (clone $base)->where('ended_at', '>=', $startsOn)] as $branch) {
                        foreach ($branch->orderBy('id')->limit($rowLimit - count($collected) + 1)->get() as $row) {
                            $attrs = $row->getAttributes();
                            foreach ($attrs as $key => $value) {
                                $attrs[$key] = $value === null ? null : (in_array($key, ['created_at', 'updated_at'], true) ? $this->instant((string) $value) : (string) $value);
                            }
                            $collected[$attrs['id']] = $attrs;
                        }
                        if (count($collected) > $rowLimit) {
                            throw new AttendanceSourceFrontierUnavailable('leave_scan_limit');
                        }
                    }
                }
                ksort($collected, SORT_STRING);

                return array_values($collected);
            });

            $afterRoster = $this->rosterReader->read($context, $actorId, $roster->revision, $rowLimit);
            $afterCut = $this->capture->capture();
            if (! $cut->equals($afterCut) || $afterRoster->revision !== $roster->revision) {
                throw new AttendanceSourceFrontierUnavailable('contingent_source_frontier_concurrent_change');
            }
        } catch (RosterIntervalsUnavailable $error) {
            throw new AttendanceSourceFrontierUnavailable($error->getMessage());
        } catch (QueryException) {
            throw new AttendanceSourceFrontierUnavailable('contingent_frontier_source_unavailable');
        }

        $leavesByEnrollment = [];
        foreach ($leaves as $leave) {
            if ($leave['ended_at'] !== null && $leave['ended_at'] < $leave['starts_at']) {
                throw new AttendanceSourceFrontierUnavailable('leave_date_order_invalid');
            }
            $leavesByEnrollment[$leave['enrollment_id']][] = $leave;
        }
        foreach ($leavesByEnrollment as $enrollmentLeaves) {
            usort($enrollmentLeaves, static fn (array $a, array $b): int => [$a['starts_at'], $a['id']] <=> [$b['starts_at'], $b['id']]);
            $prevEnd = null;
            foreach ($enrollmentLeaves as $leave) {
                if ($prevEnd !== null && ($prevEnd === 'open' || $leave['starts_at'] <= $prevEnd)) {
                    throw new AttendanceSourceFrontierUnavailable('leave_episode_ambiguous');
                }
                $prevEnd = $leave['ended_at'] ?? 'open';
            }
        }

        $overlappingLeaveIds = [];
        $openLeaveIds = [];
        foreach ($roster->intervals as $interval) {
            foreach ($leavesByEnrollment[$interval['school_enrollment_id']] ?? [] as $leave) {
                $leaveEnd = $leave['ended_at'] ?? $endsOn;
                if ($leave['starts_at'] < $interval['until_exclusive'] && $leaveEnd >= $interval['from_inclusive']) {
                    $overlappingLeaveIds[] = $leave['id'];
                    if ($leave['ended_at'] === null) {
                        $openLeaveIds[] = $leave['id'];
                    }
                }
            }
        }
        $overlappingLeaveIds = array_values(array_unique($overlappingLeaveIds));
        sort($overlappingLeaveIds, SORT_STRING);
        $openLeaveIds = array_values(array_unique($openLeaveIds));
        sort($openLeaveIds, SORT_STRING);

        $invariantGaps = [];
        if ($openLeaveIds !== []) {
            $invariantGaps[] = 'open_ended_leave_in_reporting_term';
        }
        $leavesDigest = 'contingent.leaves.v1:'.hash('sha256', json_encode($leaves, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $evidence = [
            'context_revision' => $context->revision,
            'interval_count' => count($roster->intervals),
            'invariant_gaps' => $invariantGaps,
            'leave_count' => count($leaves),
            'leaves_digest' => $leavesDigest,
            'open_leave_ids' => $openLeaveIds,
            'overlapping_leave_ids' => $overlappingLeaveIds,
            'roster_revision' => $roster->revision,
        ];

        $decision = $this->frontierContract->qualifyContingent(
            actorId: $actorId,
            context: $context,
            rosterIntervals: $roster->intervals,
            leaveIntervals: $leaves,
            captureCut: $cut,
            evidence: $evidence,
            requireComplete: $requireComplete,
        );
        if ($requireComplete && ($decision->completeness !== 'complete' || $decision->validity !== 'current')) {
            throw new AttendanceSourceFrontierUnavailable($decision->gaps[0] ?? $decision->missingInput ?? 'contingent_source_frontier_incomplete');
        }

        $frontier = new AttendanceSourceFrontier(
            selection: $context->selection,
            owner: 'Contingent',
            existingPort: 'ClassRosterIntervalsReader.read; ContingentAttendanceSourceFrontierReader.observe',
            unit: 'student_interval',
            startsOn: $startsOn,
            endsOn: $endsOn,
            contextRevision: $context->revision,
            sourceRevision: $roster->revision,
            captureCut: $cut,
            completeness: $decision->completeness,
            validity: $decision->validity,
            checkpoint: $decision->checkpoint,
            missingInput: $decision->missingInput,
            gaps: $decision->gaps,
            evidence: $evidence,
            observedAt: $roster->observedAt,
            fetchedAt: $this->instant('now'),
        );
        if ($expectedFrontierRevision !== null && ! hash_equals($expectedFrontierRevision, $frontier->revision)) {
            throw new AttendanceSourceFrontierUnavailable('contingent_source_frontier_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $frontier;
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}

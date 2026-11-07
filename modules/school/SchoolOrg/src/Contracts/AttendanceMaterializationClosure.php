<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DateTimeImmutable;

/**
 * Owning Timetable + Journal materialization and session universe closure for [starts_on, ends_on] (I02 M5-M6).
 */
final readonly class AttendanceMaterializationClosure
{
    public const VERSION = 'journal.attendance-materialization-closure.v1';

    public string $revision;

    /** @var list<string> */
    public array $gaps;

    /**
     * @param  list<array<string, mixed>>  $unmaterializedSlots
     * @param  list<array<string, mixed>>  $staleSessions
     * @param  list<string>  $gaps
     */
    public function __construct(
        public ClassTermSelection $selection,
        public string $contextRevision,
        public string $teachingRevision,
        public string $scheduleRevision,
        public string $sessionInventoryRevision,
        public string $startsOn,
        public string $endsOn,
        public ReportingCaptureCut $captureCut,
        public int $heldSessions,
        public int $cancelledSessions,
        public int $unresolvedPlannedSessions,
        public int $unresolvedCrossClassSessions,
        public array $unmaterializedSlots,
        public array $staleSessions,
        public string $completeness,
        public string $validity,
        public ?string $checkpoint,
        public ?string $missingInput,
        array $gaps,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        if ($this->heldSessions < 0 || $this->cancelledSessions < 0 || $this->unresolvedPlannedSessions < 0 || $this->unresolvedCrossClassSessions < 0) {
            throw new AttendanceMaterializationClosureUnavailable('closure_counts_negative');
        }
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $this->startsOn);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $this->endsOn);
        if ($from === false || $from->format('Y-m-d') !== $this->startsOn
            || $to === false || $to->format('Y-m-d') !== $this->endsOn
            || $this->startsOn >= $this->endsOn) {
            throw new AttendanceMaterializationClosureUnavailable('closure_period_invalid');
        }
        if (new DateTimeImmutable($this->observedAt) > new DateTimeImmutable($this->fetchedAt)) {
            throw new AttendanceMaterializationClosureUnavailable('closure_clock_order');
        }
        $decision = new AttendanceSourceFrontierDecision(
            completeness: $this->completeness,
            validity: $this->validity,
            checkpoint: $this->checkpoint,
            missingInput: $this->missingInput,
            gaps: $gaps,
        );
        if ($this->completeness === 'complete'
            && ($this->unresolvedPlannedSessions > 0
                || $this->unresolvedCrossClassSessions > 0
                || $this->unmaterializedSlots !== []
                || $this->staleSessions !== [])) {
            throw new AttendanceMaterializationClosureUnavailable('closure_complete_with_unresolved_or_stale_slots');
        }
        $this->gaps = $decision->gaps;
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION,
            'scope' => $this->selection->ids(),
            'context_revision' => $this->contextRevision,
            'teaching_revision' => $this->teachingRevision,
            'schedule_revision' => $this->scheduleRevision,
            'session_inventory_revision' => $this->sessionInventoryRevision,
            'from' => $this->startsOn,
            'to' => $this->endsOn,
            'capture_cut' => ['epoch' => $this->captureCut->epoch, 'cursor' => $this->captureCut->cursor],
            'held_sessions' => $this->heldSessions,
            'cancelled_sessions' => $this->cancelledSessions,
            'unresolved_planned_sessions' => $this->unresolvedPlannedSessions,
            'unresolved_cross_class_sessions' => $this->unresolvedCrossClassSessions,
            'unmaterialized_slots' => $this->unmaterializedSlots,
            'stale_sessions' => $this->staleSessions,
            'completeness' => $this->completeness,
            'validity' => $this->validity,
            'checkpoint' => $this->checkpoint,
            'missing_input' => $this->missingInput,
            'gaps' => $this->gaps,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function isClosed(): bool
    {
        return $this->completeness === 'complete'
            && $this->validity === 'current'
            && $this->checkpoint !== null
            && $this->missingInput === null
            && $this->gaps === []
            && $this->unresolvedPlannedSessions === 0
            && $this->unresolvedCrossClassSessions === 0
            && $this->unmaterializedSlots === []
            && $this->staleSessions === [];
    }

    /**
     * Combine SchoolOrg (M2-M4) frontier and Timetable/Journal (M5-M6) materialization closure into sources.context.
     *
     * @return array<string, mixed>
     */
    public function reportContextSource(AttendanceSourceFrontier $schoolOrgFrontier): array
    {
        if ($schoolOrgFrontier->owner !== 'SchoolOrg'
            || $schoolOrgFrontier->selection->ids() !== $this->selection->ids()
            || $schoolOrgFrontier->contextRevision !== $this->contextRevision
            || $schoolOrgFrontier->startsOn !== $this->startsOn
            || $schoolOrgFrontier->endsOn !== $this->endsOn) {
            throw new AttendanceMaterializationClosureUnavailable('context_frontier_closure_binding_mismatch');
        }
        $complete = $schoolOrgFrontier->isComplete() && $this->isClosed();
        $validity = ($schoolOrgFrontier->validity === 'stale' || $this->validity === 'stale') ? 'stale' : 'current';
        $gaps = $complete ? [] : array_values(array_unique([...$schoolOrgFrontier->gaps, ...$this->gaps]));
        $observedAt = $schoolOrgFrontier->observedAt <= $this->observedAt ? $schoolOrgFrontier->observedAt : $this->observedAt;
        $fetchedAt = $schoolOrgFrontier->fetchedAt >= $this->fetchedAt ? $schoolOrgFrontier->fetchedAt : $this->fetchedAt;

        return [
            'owner' => 'SchoolOrg',
            'existing_port' => 'ClassTermContextReader.read; ClassTermGroupMembershipIntervalsReader.read; SchoolOrgAttendanceSourceFrontierReader.observe; TimetableAttendanceMaterializationReader.read',
            'missing_input' => $complete ? null : ($schoolOrgFrontier->missingInput ?? $this->missingInput ?? 'historical_calendar_and_session_inventory_closure_missing'),
            'returned_scope' => $this->selection->ids(),
            'validity' => $validity,
            'availability' => 'available',
            'source_revision' => $schoolOrgFrontier->sourceRevision.'+'.$this->scheduleRevision,
            'checkpoint' => $complete ? $schoolOrgFrontier->checkpoint.'+'.$this->checkpoint : null,
            'observed_at' => $observedAt,
            'fetched_at' => $fetchedAt,
            'completeness' => $complete ? 'complete' : 'partial',
            'coverage' => [
                'from' => $this->startsOn,
                'to' => $this->endsOn,
                'gaps' => $gaps,
            ],
            'unit' => 'context',
        ];
    }

    /** @return array<string, mixed> */
    public function reportAttendanceSource(): array
    {
        $gaps = $this->isClosed()
            ? ['exact_roster_group_calendar_opportunities_and_attendance_missing']
            : array_values(array_unique([...$this->gaps, 'exact_roster_group_calendar_opportunities_and_attendance_missing']));

        return [
            'owner' => 'Journal',
            'existing_port' => 'ClassTermSessionInventoryReader.read; JournalAttendanceMaterializationClosureReader.observe',
            'missing_input' => 'held_opportunities_attendance_and_closure_missing',
            'returned_scope' => $this->selection->ids(),
            'validity' => $this->validity,
            'availability' => 'available',
            'source_revision' => $this->revision,
            'checkpoint' => null,
            'observed_at' => $this->observedAt,
            'fetched_at' => $this->fetchedAt,
            'completeness' => 'partial',
            'coverage' => [
                'from' => $this->startsOn,
                'to' => $this->endsOn,
                'gaps' => $gaps,
            ],
            'unit' => 'student_session',
        ];
    }
}

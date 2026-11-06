<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Retained current Journal projection; neither a denominator nor a complete universe/authority receipt. */
final readonly class ClassTermSessionInventory
{
    public const VERSION = 'journal.class-term-session-inventory.v1';

    public string $revision;

    public function __construct(
        public ClassTermSelection $selection,
        public string $contextRevision,
        public string $teachingRevision,
        public string $startsOn,
        public string $endsOn,
        public array $sessions,
        public array $unresolvedSessions,
        public array $dependencies,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION, 'scope' => $selection->ids(), 'context_revision' => $contextRevision,
            'teaching_revision' => $teachingRevision, 'from' => $startsOn, 'to' => $endsOn,
            'sessions' => $sessions, 'unresolved_sessions' => $unresolvedSessions, 'dependencies' => $dependencies,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function reportSource(): array
    {
        return ['owner' => 'Journal', 'existing_port' => 'ClassTermSessionInventoryReader.read',
            'missing_input' => 'held_opportunities_attendance_and_closure_missing',
            'returned_scope' => $this->selection->ids(), 'validity' => 'current', 'availability' => 'available',
            'source_revision' => $this->revision, 'checkpoint' => null,
            'observed_at' => $this->observedAt, 'fetched_at' => $this->fetchedAt,
            'completeness' => 'partial', 'coverage' => ['from' => $this->startsOn, 'to' => $this->endsOn, 'gaps' => [
                'historical_session_materialization_baseline_and_change_frontier_missing',
                'historical_teaching_and_group_applicability_missing',
                'cross_class_group_applicability_unqualified',
                'exact_roster_group_calendar_opportunities_and_attendance_missing',
                'journal_session_universe_and_attendance_closure_missing',
            ]], 'unit' => 'student_session'];
    }
}

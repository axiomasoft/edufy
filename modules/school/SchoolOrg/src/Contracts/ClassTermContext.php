<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Current owner projection, not a durable version, closure receipt or permission. */
final readonly class ClassTermContext
{
    public const VERSION = 'schoolorg.class-term-context.v1';

    public string $revision;

    /** @param array<string, mixed> $facts Validated owner projection, with deterministic field/list ordering. */
    public function __construct(
        public ClassTermSelection $selection,
        public array $facts,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        // Fixed projection encoding v1, not an arbitrary JSON canonicalization protocol.
        $this->revision = self::VERSION.':'.hash('sha256', json_encode(
            ['contract' => self::VERSION, 'scope' => $selection->ids(), 'facts' => $facts],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /** @return array<string, mixed> */
    public function reportScope(): array
    {
        return [...$this->selection->ids(), 'period_kind' => 'org_term',
            'term_type' => $this->facts['term']['term_type'], 'term_number' => $this->facts['term']['number'],
            'grade' => $this->facts['class']['grade'], 'timezone' => $this->facts['school']['timezone'],
            'starts_on' => $this->facts['term']['starts_on'], 'ends_on' => $this->facts['term']['ends_on'],
            'purpose' => 'internal_class_term_attendance_review',
            'audience' => ['kind' => 'assigned_school_staff', 'school_id' => $this->selection->schoolId, 'assignment_revision' => null]];
    }

    /** @return array<string, mixed> */
    public function reportSource(): array
    {
        return ['owner' => 'SchoolOrg', 'existing_port' => 'ClassTermContextReader.read',
            'missing_input' => 'historical_calendar_and_session_inventory_closure_missing',
            'returned_scope' => $this->selection->ids(), 'validity' => 'current', 'availability' => 'available',
            'source_revision' => $this->revision, 'checkpoint' => null,
            'observed_at' => $this->observedAt, 'fetched_at' => $this->fetchedAt,
            'completeness' => 'partial', 'coverage' => ['from' => $this->facts['term']['starts_on'],
                'to' => $this->facts['term']['ends_on'], 'gaps' => [
                    'historical_calendar_baseline_and_change_frontier_missing',
                    'timetable_materialization_and_journal_closure_missing',
                ]], 'unit' => 'context'];
    }
}

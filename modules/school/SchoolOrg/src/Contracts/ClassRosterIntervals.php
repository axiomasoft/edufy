<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Sensitive transient source data. Not serializable report content, admission or a closure receipt. */
final readonly class ClassRosterIntervals
{
    public const string VERSION = 'contingent.class-term-intervals.v1';

    /** @param list<array<string, mixed>> $intervals Provenance-preserving, half-open class participation. */
    public function __construct(
        public ClassTermContext $context,
        public array $intervals,
        public string $revision,
        public string $observedAt,
        public string $fetchedAt,
    ) {}

    /** @return array<string, mixed> Value-only envelope without student IDs, row IDs, individual intervals or counts. */
    public function reportSource(): array
    {
        return [
            'owner' => 'Contingent',
            'existing_port' => 'ClassRosterIntervalsReader.read',
            'missing_input' => 'historical_roster_baseline_and_frontier_missing',
            'returned_scope' => $this->context->selection->ids(),
            'validity' => 'current',
            'availability' => 'available',
            'source_revision' => $this->revision,
            'checkpoint' => null,
            'observed_at' => $this->observedAt,
            'fetched_at' => $this->fetchedAt,
            'completeness' => 'partial',
            'coverage' => [
                'from' => $this->context->facts['term']['starts_on'],
                'to' => $this->context->facts['term']['ends_on'],
                'gaps' => ['verified_opening_baseline_missing', 'authoritative_change_frontier_missing'],
            ],
            'unit' => 'student_interval',
        ];
    }
}

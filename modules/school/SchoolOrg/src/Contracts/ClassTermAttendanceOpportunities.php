<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DateTimeImmutable;

/**
 * Exact dated class-term attendance opportunities and 5-status + unmarked counts (I02 M7).
 * Intersects active class roster intervals, dated subgroup membership intervals, obligation/exemption policy,
 * and held sessions on each exact date in [starts_on, ends_on].
 */
final readonly class ClassTermAttendanceOpportunities
{
    public const VERSION = 'journal.class-term-attendance-opportunities.v1';

    private const MAX_COUNT = 9007199254740991;

    private const COUNT_KEYS = [
        'expected',
        'present',
        'late',
        'remote',
        'absent',
        'excused',
        'unmarked',
        'held_sessions',
        'cancelled_sessions',
        'unresolved_planned_sessions',
    ];

    private const BREAKDOWN_KEYS = [
        'present',
        'late',
        'remote',
        'absent_unexcused',
        'absent_excused',
        'absent_illness',
        'unmarked',
        'exempted',
    ];

    public string $revision;

    /** @var array<string, int> */
    public array $counts;

    /** @var array<string, int> */
    public array $statusBreakdown;

    /** @var list<array<string, mixed>> */
    public array $opportunities;

    /** @var list<string> */
    public array $gaps;

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, int>  $statusBreakdown
     * @param  list<array<string, mixed>>  $opportunities
     * @param  list<string>  $gaps
     */
    public function __construct(
        public ClassTermSelection $selection,
        public string $contextRevision,
        public string $teachingRevision,
        public string $membershipRevision,
        public string $rosterRevision,
        public string $schoolOrgFrontierRevision,
        public string $contingentFrontierRevision,
        public string $materializationClosureRevision,
        public string $sessionInventoryRevision,
        public string $policyRevision,
        public ReportingCaptureCut $captureCut,
        public string $startsOn,
        public string $endsOn,
        array $counts,
        array $statusBreakdown,
        array $opportunities,
        public string $completeness,
        public string $validity,
        public ?string $checkpoint,
        public ?string $missingInput,
        array $gaps,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $this->startsOn);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $this->endsOn);
        if ($from === false || $from->format('Y-m-d') !== $this->startsOn
            || $to === false || $to->format('Y-m-d') !== $this->endsOn
            || $this->startsOn >= $this->endsOn) {
            throw new AttendanceOpportunitiesUnavailable('opportunities_period_invalid');
        }
        if (new DateTimeImmutable($this->observedAt) > new DateTimeImmutable($this->fetchedAt)) {
            throw new AttendanceOpportunitiesUnavailable('opportunities_clock_order');
        }
        foreach (self::COUNT_KEYS as $key) {
            if (! array_key_exists($key, $counts) || ! is_int($counts[$key]) || $counts[$key] < 0 || $counts[$key] > self::MAX_COUNT) {
                throw new AttendanceOpportunitiesUnavailable('opportunities_count_invalid:'.$key);
            }
        }
        foreach (self::BREAKDOWN_KEYS as $key) {
            if (! array_key_exists($key, $statusBreakdown) || ! is_int($statusBreakdown[$key]) || $statusBreakdown[$key] < 0 || $statusBreakdown[$key] > self::MAX_COUNT) {
                throw new AttendanceOpportunitiesUnavailable('opportunities_breakdown_invalid:'.$key);
            }
        }
        $sum = $counts['present'] + $counts['late'] + $counts['remote'] + $counts['absent'] + $counts['excused'] + $counts['unmarked'];
        if ($sum !== $counts['expected'] || $sum > self::MAX_COUNT) {
            throw new AttendanceOpportunitiesUnavailable('opportunity_total_mismatch');
        }
        if ($counts['held_sessions'] === 0 && $counts['expected'] > 0) {
            throw new AttendanceOpportunitiesUnavailable('opportunities_without_held_sessions');
        }
        if ($statusBreakdown['present'] !== $counts['present']
            || $statusBreakdown['late'] !== $counts['late']
            || $statusBreakdown['remote'] !== $counts['remote']
            || $statusBreakdown['absent_unexcused'] !== $counts['absent']
            || ($statusBreakdown['absent_excused'] + $statusBreakdown['absent_illness']) !== $counts['excused']
            || $statusBreakdown['unmarked'] !== $counts['unmarked']
            || count($opportunities) !== $counts['expected']) {
            throw new AttendanceOpportunitiesUnavailable('opportunity_breakdown_mismatch');
        }
        $decision = new AttendanceSourceFrontierDecision(
            completeness: $this->completeness,
            validity: $this->validity,
            checkpoint: $this->checkpoint,
            missingInput: $this->missingInput,
            gaps: $gaps,
        );
        if ($this->completeness === 'complete' && $counts['unresolved_planned_sessions'] > 0) {
            throw new AttendanceOpportunitiesUnavailable('complete_opportunities_with_unresolved_planned_sessions');
        }
        usort($opportunities, static fn (array $a, array $b): int => [$a['date'], $a['session_id'], $a['student_id']] <=> [$b['date'], $b['session_id'], $b['student_id']]);
        $seen = [];
        foreach ($opportunities as $opp) {
            $pair = $opp['session_id'].':'.$opp['student_id'];
            if (isset($seen[$pair])) {
                throw new AttendanceOpportunitiesUnavailable('duplicate_student_session_opportunity');
            }
            $seen[$pair] = true;
        }
        $orderedCounts = [];
        foreach (self::COUNT_KEYS as $key) {
            $orderedCounts[$key] = $counts[$key];
        }
        $orderedBreakdown = [];
        foreach (self::BREAKDOWN_KEYS as $key) {
            $orderedBreakdown[$key] = $statusBreakdown[$key];
        }
        $this->counts = $orderedCounts;
        $this->statusBreakdown = $orderedBreakdown;
        $this->opportunities = array_values($opportunities);
        $this->gaps = $decision->gaps;
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION,
            'scope' => $this->selection->ids(),
            'context_revision' => $this->contextRevision,
            'teaching_revision' => $this->teachingRevision,
            'membership_revision' => $this->membershipRevision,
            'roster_revision' => $this->rosterRevision,
            'schoolorg_frontier_revision' => $this->schoolOrgFrontierRevision,
            'contingent_frontier_revision' => $this->contingentFrontierRevision,
            'materialization_closure_revision' => $this->materializationClosureRevision,
            'session_inventory_revision' => $this->sessionInventoryRevision,
            'policy_revision' => $this->policyRevision,
            'capture_cut' => ['epoch' => $this->captureCut->epoch, 'cursor' => $this->captureCut->cursor],
            'from' => $this->startsOn,
            'to' => $this->endsOn,
            'counts' => $this->counts,
            'status_breakdown' => $this->statusBreakdown,
            'opportunities' => $this->opportunities,
            'completeness' => $this->completeness,
            'validity' => $this->validity,
            'checkpoint' => $this->checkpoint,
            'missing_input' => $this->missingInput,
            'gaps' => $this->gaps,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function isComplete(): bool
    {
        return $this->completeness === 'complete'
            && $this->validity === 'current'
            && $this->checkpoint !== null
            && $this->missingInput === null
            && $this->gaps === []
            && $this->counts['unresolved_planned_sessions'] === 0;
    }

    /** @return array<string, int> */
    public function reportCounts(): array
    {
        return $this->counts;
    }

    /** @return array<string, mixed> */
    public function reportAttendanceSource(): array
    {
        return [
            'owner' => 'Journal',
            'existing_port' => 'ClassTermSessionInventoryReader.read; JournalAttendanceMaterializationClosureReader.observe; ClassTermAttendanceOpportunitiesReader.observe',
            'missing_input' => $this->missingInput,
            'returned_scope' => $this->selection->ids(),
            'validity' => $this->validity,
            'availability' => 'available',
            'source_revision' => $this->revision,
            'checkpoint' => $this->checkpoint,
            'observed_at' => $this->observedAt,
            'fetched_at' => $this->fetchedAt,
            'completeness' => $this->completeness,
            'coverage' => [
                'from' => $this->startsOn,
                'to' => $this->endsOn,
                'gaps' => $this->gaps,
            ],
            'unit' => 'student_session',
        ];
    }
}

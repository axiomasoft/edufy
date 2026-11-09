<?php

declare(strict_types=1);

namespace Contingent\Tests\Unit\Reporting;

use Contingent\Application\Reporting\ClassRosterIntervalMapping;
use Contingent\Contracts\ClassRosterIntervals;
use Contingent\Contracts\RosterIntervalsUnavailable;
use Contingent\Tests\Support\RosterProjectionFixture as F;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\ClassTermContext;

final class ClassRosterIntervalsTest extends ServiceTestCase
{
    public function test_clips_half_open_intervals_and_preserves_departed_transfer_and_reentry_provenance(): void
    {
        $classes = [F::classRow(10, 90, '2025-08-01', '2025-09-15'),
            F::classRow(11, 90, '2025-09-15', '2025-10-01', F::id(8)),
            F::classRow(12, 90, '2025-10-01'), F::classRow(13, 91, '2025-10-31', '2025-11-02'),
            F::classRow(14, 92, '2025-09-20', '2025-09-20')];
        $result = $this->map($classes, [F::schoolRow(20, 90, '2025-08-01'), F::schoolRow(21, 91)]);
        self::assertCount(3, $result->intervals);
        self::assertSame(['2025-09-01', '2025-09-15'], [$result->intervals[0]['from_inclusive'], $result->intervals[0]['until_exclusive']]);
        self::assertSame(['2025-10-01', '2025-11-01'], [$result->intervals[1]['from_inclusive'], $result->intervals[1]['until_exclusive']]);
        self::assertSame('2025-08-01', $result->intervals[0]['enrolled_at']);
        self::assertSame(F::id(20), $result->intervals[0]['school_enrollment_id']);
        self::assertSame('2025-10-31', $result->intervals[2]['from_inclusive']);
        self::assertSame('partial', $result->reportSource()['completeness']);
        self::assertNull($result->reportSource()['checkpoint']);
        self::assertSame(['verified_opening_baseline_missing', 'authoritative_change_frontier_missing'], $result->reportSource()['coverage']['gaps']);
    }

    public function test_empty_rows_remain_partial_and_observation_times_do_not_change_revision(): void
    {
        $one = $this->map([], []);
        $two = $this->map([], [], '2026-11-05T17:01:00Z', '2026-11-05T17:01:01Z');
        self::assertSame([], $one->intervals);
        self::assertSame('partial', $one->reportSource()['completeness']);
        self::assertSame($one->revision, $two->revision);
        self::assertNotSame($one->reportSource(), $two->reportSource());
    }

    public function test_digest_binds_row_membership_values_context_and_dependency_rows_but_not_query_order(): void
    {
        $classes = [F::classRow(11, 91), F::classRow(10, 90)];
        $schools = [F::schoolRow(21, 91), F::schoolRow(20, 90)];
        $one = $this->map($classes, $schools);
        self::assertSame($one->revision, $this->map(array_reverse($classes), array_reverse($schools))->revision);
        $classes[0]['enrolled_at'] = '2025-09-02';
        self::assertNotSame($one->revision, $this->map($classes, $schools)->revision);
        self::assertNotSame($one->revision, $this->map([$classes[1]], [$schools[1]])->revision);
        $schools[0]['updated_at'] = '2026-11-05T16:30:00.000000Z';
        self::assertNotSame($this->map($classes, [F::schoolRow(21, 91), F::schoolRow(20, 90)])->revision, $this->map($classes, $schools)->revision);
        $context = F::context();
        $changed = new ClassTermContext($context->selection, [...$context->facts, 'calendar' => []], $context->observedAt, $context->fetchedAt);
        self::assertNotSame($one->revision, (new ClassRosterIntervalMapping)->map($changed, [F::classRow(11, 91), F::classRow(10, 90)],
            [F::schoolRow(21, 91), F::schoolRow(20, 90)], '2026-11-05T17:00:00Z', '2026-11-05T17:00:01Z')->revision);
    }

    public static function invalidRows(): array
    {
        return [
            'orphan' => [[F::classRow(10, 90)], [], 'school_episode_coverage_mismatch'],
            'school gap' => [[F::classRow(10, 90)], [F::schoolRow(20, 90, '2025-09-02')], 'school_episode_coverage_mismatch'],
            'short school episode' => [[F::classRow(10, 90)], [F::schoolRow(20, 90, '2025-09-01', '2025-10-31')], 'school_episode_coverage_mismatch'],
            'duplicate row' => [[F::classRow(10, 90), F::classRow(10, 90)], [F::schoolRow(20, 90)], 'duplicate_enrollment_row'],
            'same class overlap' => [[F::classRow(10, 90, '2025-09-01', '2025-10-01'), F::classRow(11, 90, '2025-09-15')], [F::schoolRow(20, 90)], 'class_episode_ambiguous'],
            'other class overlap' => [[F::classRow(10, 90), F::classRow(11, 90, '2025-09-15', '2025-10-01', F::id(8))], [F::schoolRow(20, 90)], 'class_episode_ambiguous'],
            'school overlap' => [[F::classRow(10, 90)], [F::schoolRow(20, 90), F::schoolRow(21, 90, '2025-09-15', '2025-10-01')], 'school_episode_ambiguous'],
            'reversed' => [[F::classRow(10, 90, '2025-09-20', '2025-09-10')], [], 'enrollment_date_order_invalid'],
            'invalid date' => [[F::classRow(10, 90, '2025-09-31')], [], 'enrollment_date_invalid'],
            'foreign school' => [[[...F::classRow(10, 90), 'school_id' => F::id(9)]], [], 'enrollment_scope_mismatch'],
            'invalid active' => [[[...F::classRow(10, 90), 'is_active' => false]], [], 'enrollment_state_mismatch'],
            'invalid school state' => [[F::classRow(10, 90)], [[...F::schoolRow(20, 90), 'status' => 'left']], 'enrollment_state_mismatch'],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_rejects_inconsistent_current_retained_rows_without_disclosing_subjects(array $classes, array $schools, string $reason): void
    {
        try {
            $this->map($classes, $schools);
            self::fail('Expected roster refusal.');
        } catch (RosterIntervalsUnavailable $error) {
            self::assertSame($reason, $error->getMessage());
            self::assertStringNotContainsString(F::id(90), $error->getMessage());
        }
    }

    public function test_a_school_readmission_boundary_does_not_allow_one_orphan_class_episode_to_bridge_it(): void
    {
        $schools = [F::schoolRow(20, 90, '2025-09-01', '2025-10-01'), F::schoolRow(21, 90, '2025-10-01')];
        $this->expectExceptionMessage('school_episode_coverage_mismatch');
        $this->map([F::classRow(10, 90)], $schools);
    }

    private function map(array $classes, array $schools, string $observed = '2026-11-05T17:00:00Z', string $fetched = '2026-11-05T17:00:01Z'): ClassRosterIntervals
    {
        return (new ClassRosterIntervalMapping)->map(F::context(), $classes, $schools, $observed, $fetched);
    }
}

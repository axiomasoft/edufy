<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;
use SchoolOrg\Tests\Support\GroupMembershipSamples as Samples;

final class ClassTermGroupMembershipIntervalsTest extends ServiceTestCase
{
    private function snapshot(array $rows, string $observed = '2026-11-06T00:00:04Z'): ClassTermGroupMembershipIntervals
    {
        return new ClassTermGroupMembershipIntervals(Samples::teaching(), $rows, $observed, '2026-11-06T00:00:06Z');
    }

    public function test_revision_sorts_rows_and_excludes_observation_times_but_binds_teaching_context_and_membership(): void
    {
        $rows = [Samples::row(), Samples::row(['id' => Samples::id(5), 'group_id' => Samples::id(2)])];
        $one = $this->snapshot($rows);
        self::assertSame($one->revision, $this->snapshot(array_reverse($rows), '2026-11-06T00:00:05Z')->revision);
        self::assertNotSame($one->revision, $this->snapshot([])->revision);
        self::assertNotSame($one->revision, $this->snapshot([Samples::row(['student_id' => Samples::id(6)]), $rows[1]])->revision);
        $teaching = Samples::teaching(change: ['is_active' => true]);
        self::assertNotSame($one->revision, (new ClassTermGroupMembershipIntervals($teaching, $rows, $one->observedAt, $one->fetchedAt))->revision);
        $context = Samples::context(['name' => 'Corrected term']);
        self::assertNotSame($one->revision, (new ClassTermGroupMembershipIntervals(Samples::teaching($context), $rows, $one->observedAt, $one->fetchedAt))->revision);
    }

    public function test_adjacent_return_episodes_and_distinct_group_overlap_are_retained_without_inferring_eligibility(): void
    {
        $start = Samples::context()->facts['term']['starts_on'];
        $split = (new \DateTimeImmutable($start))->modify('+1 day')->format('Y-m-d');
        $source = $this->snapshot([Samples::row(['left_at' => $split]),
            Samples::row(['id' => Samples::id(5), 'joined_at' => $split]),
            Samples::row(['id' => Samples::id(6), 'group_id' => Samples::id(2)])]);
        self::assertCount(3, $source->intervals);
        self::assertSame('partial', $source->reportSource()['completeness']);
        self::assertNull($source->reportSource()['checkpoint']);
        self::assertContains('dated_roster_intersection_and_obligation_policy_unqualified', $source->reportSource()['coverage']['gaps']);
    }

    public static function invalidRows(): array
    {
        return [
            'duplicate identity' => ['duplicate', 'membership_identity_ambiguous'],
            'overlap' => ['overlap', 'membership_intervals_ambiguous'],
            'nonpositive' => ['nonpositive', 'membership_interval_invalid'],
            'invalid date' => ['date', 'membership_interval_invalid'],
            'foreign school' => ['school', 'membership_scope_mismatch'],
            'unknown group' => ['group', 'membership_scope_mismatch'],
            'invalid identity' => ['identity', 'membership_identity_invalid'],
            'left on first date' => ['left', 'membership_interval_invalid'],
            'joined after last date' => ['joined', 'membership_interval_invalid'],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_or_ambiguous_intervals_refuse_instead_of_guessing(string $case, string $reason): void
    {
        $context = Samples::context();
        $row = Samples::row();
        $rows = match ($case) {
            'duplicate' => [$row, $row],
            'overlap' => [$row, Samples::row(['id' => Samples::id(5)])],
            'nonpositive', 'left' => [Samples::row(['left_at' => $row['joined_at']])],
            'date' => [Samples::row(['joined_at' => '2025-02-30'])],
            'school' => [Samples::row(['school_id' => Samples::id(8)])],
            'group' => [Samples::row(['group_id' => Samples::id(8)])],
            'identity' => [Samples::row(['student_id' => 'body-student'])],
            'joined' => [Samples::row(['joined_at' => (new \DateTimeImmutable($context->facts['term']['ends_on']))->modify('+1 day')->format('Y-m-d')])],
        };
        $this->expectExceptionMessage($reason);
        $this->expectException(GroupMembershipIntervalsUnavailable::class);
        $this->snapshot($rows);
    }

    public function test_empty_retained_rows_remain_partial_and_source_times_must_be_ordered(): void
    {
        self::assertSame('partial', $this->snapshot([])->reportSource()['completeness']);
        $this->expectExceptionMessage('source_clock_order');
        $this->snapshot([], '2026-11-06T01:00:00Z');
    }
}

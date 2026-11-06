<?php

declare(strict_types=1);

namespace Journal\Tests\Unit\Reporting;

use Journal\Application\Reporting\ClassTermSessionInventoryMapping;
use Journal\Tests\Support\SessionProjectionFixture as F;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Contracts\SessionInventoryUnavailable;

final class ClassTermSessionInventoryTest extends TestCase
{
    public function test_retained_statuses_and_observation_time_are_distinct_from_revision(): void
    {
        $mapper = new ClassTermSessionInventoryMapping;
        foreach (['planned', 'held', 'cancelled'] as $status) {
            $row = [...F::row(), 'status' => $status];
            $one = $mapper->map(F::teaching(), [$row], F::TIME, F::TIME);
            $two = $mapper->map(F::teaching(), [$row], F::TIME, '2026-11-05T18:00:00Z');
            self::assertSame($status, $one->sessions[0]['status']);
            self::assertSame($one->revision, $two->revision);
            self::assertSame('partial', $one->reportSource()['completeness']);
            self::assertNull($one->reportSource()['checkpoint']);
        }
        self::assertNotSame($one->revision, $mapper->map(F::teaching(), [], F::TIME, F::TIME)->revision);
    }

    public static function invalid(): array
    {
        return [
            'foreign school' => [['school_id' => F::id(99)], 'session_scope_or_date_mismatch'],
            'before term' => [['date' => '2025-08-31'], 'session_scope_or_date_mismatch'],
            'after term' => [['date' => '2025-11-01'], 'session_scope_or_date_mismatch'],
            'invalid date' => [['date' => '2025-09-31'], 'session_scope_or_date_mismatch'],
            'unknown status' => [['status' => 'missing'], 'session_state_invalid'],
            'unknown mode' => [['delivery_mode' => 'hybrid'], 'session_state_invalid'],
            'subject missing' => [['class_subject_id' => F::id(99)], 'session_teaching_mismatch'],
            'audience mismatch' => [['class_id' => F::id(99)], 'session_teaching_mismatch'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_scope_date_status_and_binding_fail_closed(array $change, string $reason): void
    {
        $this->expectExceptionMessage($reason);
        (new ClassTermSessionInventoryMapping)->map(F::teaching(), [[...F::row(), ...$change]], F::TIME, F::TIME);
    }

    public function test_duplicate_and_ambiguous_slots_are_not_counted_twice(): void
    {
        $this->expectExceptionMessage('ambiguous_session_slot');
        (new ClassTermSessionInventoryMapping)->map(F::teaching(), [F::row(), [...F::row(), 'id' => F::id(21)]], F::TIME, F::TIME);
    }

    public function test_cross_class_group_is_unresolved_and_subgroup_is_structurally_applicable_even_inactive(): void
    {
        foreach ([null, F::id(2)] as $class) {
            $group = ['id' => F::id(30), 'school_id' => F::id(1), 'class_id' => $class,
                'academic_year_id' => F::id(3), 'kind' => 'stream', 'is_active' => false];
            $subject = [...F::subject(), 'class_id' => null, 'group_id' => $group['id']];
            $result = (new ClassTermSessionInventoryMapping)->map(F::teaching(groups: [$group], subjects: [$subject]),
                [[...F::row(), 'class_id' => null, 'group_id' => $group['id']]], F::TIME, F::TIME);
            self::assertCount($class === null ? 0 : 1, $result->sessions);
            self::assertCount($class === null ? 1 : 0, $result->unresolvedSessions);
        }
    }

    public function test_dependencies_change_revision_without_updated_at_and_input_order_is_stable(): void
    {
        $mapper = new ClassTermSessionInventoryMapping;
        $row = F::row();
        $other = [...$row, 'id' => F::id(22), 'date' => '2025-09-06'];
        $one = $mapper->map(F::teaching(), [$row, $other], F::TIME, F::TIME);
        self::assertSame($one->revision, $mapper->map(F::teaching(), [$other, $row], F::TIME, F::TIME)->revision);
        self::assertNotSame($one->revision, $mapper->map(F::teaching(), [$row, [...$other, 'status' => 'cancelled']], F::TIME, F::TIME)->revision);
        $teaching = F::teaching(subjects: [[...F::subject(), 'discipline_id' => F::id(98)]]);
        self::assertNotSame($one->revision, $mapper->map($teaching, [$row, $other], F::TIME, F::TIME)->revision);
    }

    public function test_future_observation_is_rejected(): void
    {
        $this->expectException(SessionInventoryUnavailable::class);
        (new ClassTermSessionInventoryMapping)->map(F::teaching(), [], '2026-11-06T00:00:00Z', F::TIME);
    }
}

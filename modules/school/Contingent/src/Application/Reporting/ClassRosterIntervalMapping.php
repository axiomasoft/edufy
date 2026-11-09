<?php

declare(strict_types=1);

namespace Contingent\Application\Reporting;

use Contingent\Contracts\ClassRosterIntervals;
use Contingent\Contracts\RosterIntervalsUnavailable;
use DateTimeImmutable;
use SchoolOrg\Contracts\ClassTermContext;

/** Pure mapping of bounded, coherent owning projections. No active-roster substitution or closure claim. */
final class ClassRosterIntervalMapping
{
    /**
     * @param  list<array<string, mixed>>  $classes  All overlapping class rows for enumerated students, across classes in this school.
     * @param  list<array<string, mixed>>  $schools  Their overlapping school episodes; never filtered by current status.
     */
    public function map(ClassTermContext $context, array $classes, array $schools, string $observedAt, string $fetchedAt): ClassRosterIntervals
    {
        $from = $context->facts['term']['starts_on'];
        $until = (new DateTimeImmutable($context->facts['term']['ends_on']))->modify('+1 day')->format('Y-m-d');
        $classes = $this->ordered($classes);
        $schools = $this->ordered($schools);
        $classSpans = $this->spans($classes, $context, $from, $until, false);
        $schoolSpans = $this->spans($schools, $context, $from, $until, true);
        $intervals = [];
        foreach ($classSpans as $student => $spans) {
            foreach ($spans as $span) {
                $row = $span['row'];
                if ($row['class_id'] !== $context->selection->classId) {
                    continue;
                }
                $covering = array_values(array_filter($schoolSpans[$student] ?? [],
                    static fn (array $school): bool => $school['from'] <= $span['from'] && $school['until'] >= $span['until']));
                if (count($covering) !== 1) {
                    throw new RosterIntervalsUnavailable('school_episode_coverage_mismatch');
                }
                $intervals[] = ['student_id' => $student, 'class_enrollment_id' => $row['id'],
                    'school_enrollment_id' => $covering[0]['row']['id'], 'enrolled_at' => $row['enrolled_at'], 'left_at' => $row['left_at'],
                    'from_inclusive' => $span['from'], 'until_exclusive' => $span['until']];
            }
        }
        if (new DateTimeImmutable($observedAt) > new DateTimeImmutable($fetchedAt)) {
            throw new RosterIntervalsUnavailable('observation_after_fetch');
        }
        $revision = ClassRosterIntervals::VERSION.':'.hash('sha256', json_encode([
            'contract' => ClassRosterIntervals::VERSION, 'scope' => $context->selection->ids(), 'context_revision' => $context->revision,
            'from' => $from, 'until_exclusive' => $until, 'class_rows' => $classes, 'school_rows' => $schools,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return new ClassRosterIntervals($context, $intervals, $revision, $observedAt, $fetchedAt);
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private function ordered(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        if (count(array_unique(array_column($rows, 'id'))) !== count($rows)) {
            throw new RosterIntervalsUnavailable('duplicate_enrollment_row');
        }
        foreach ($rows as &$row) {
            ksort($row, SORT_STRING);
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows @return array<string, list<array<string, mixed>>> */
    private function spans(array $rows, ClassTermContext $context, string $from, string $until, bool $school): array
    {
        $result = [];
        foreach ($rows as $row) {
            if ($row['school_id'] !== $context->selection->schoolId) {
                throw new RosterIntervalsUnavailable('enrollment_scope_mismatch');
            }
            foreach ([$row['enrolled_at'], $row['left_at']] as $date) {
                if ($date !== null) {
                    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                    if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                        throw new RosterIntervalsUnavailable('enrollment_date_invalid');
                    }
                }
            }
            if ($row['left_at'] !== null && $row['left_at'] < $row['enrolled_at']) {
                throw new RosterIntervalsUnavailable('enrollment_date_order_invalid');
            }
            if ($school ? (! in_array($row['status'], ['active', 'academic_leave', 'left'], true)
                || (($row['status'] === 'left') !== ($row['left_at'] !== null)))
                : ($row['is_active'] !== ($row['left_at'] === null))) {
                throw new RosterIntervalsUnavailable('enrollment_state_mismatch');
            }
            $start = max($from, $row['enrolled_at']);
            $end = min($until, $row['left_at'] ?? $until);
            if ($start < $end) {
                $result[$row['student_id']][] = ['from' => $start, 'until' => $end, 'row' => $row];
            }
        }
        ksort($result, SORT_STRING);
        foreach ($result as &$spans) {
            usort($spans, static fn (array $a, array $b): int => [$a['from'], $a['row']['id']] <=> [$b['from'], $b['row']['id']]);
            $end = null;
            foreach ($spans as $span) {
                if ($end !== null && $span['from'] < $end) {
                    throw new RosterIntervalsUnavailable($school ? 'school_episode_ambiguous' : 'class_episode_ambiguous');
                }
                $end = $span['until'];
            }
        }

        return $result;
    }
}

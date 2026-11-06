<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use DateTimeImmutable;
use DateTimeZone;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;

/** Exact, bounded owner projections only; no request labels/dates, fallback year or inferred scheme. */
final class ClassTermContextMapping
{
    /**
     * @param  array<string, mixed>|null  $school
     * @param  array<string, mixed>|null  $class
     * @param  array<string, mixed>|null  $year
     * @param  list<array<string, mixed>>  $terms  All selected-year terms, including ambiguity dependencies.
     * @param  list<array<string, mixed>>  $calendar  School rows in the selected term's date interval.
     */
    public function map(ClassTermSelection $selection, ?array $school, ?array $class, ?array $year, array $terms, array $calendar, string $observedAt, string $fetchedAt): ClassTermContext
    {
        if ($school === null || $class === null || $year === null) {
            throw new ContextSnapshotUnavailable('context_absent');
        }
        if ($school['id'] !== $selection->schoolId || $class['id'] !== $selection->classId || $year['id'] !== $selection->academicYearId
            || $class['school_id'] !== $selection->schoolId || $year['school_id'] !== $selection->schoolId
            || $class['academic_year_id'] !== $selection->academicYearId) {
            throw new ContextSnapshotUnavailable('context_scope_mismatch');
        }
        if (! $school['is_active'] || ! $class['is_active']) {
            throw new ContextSnapshotUnavailable('context_inactive');
        }
        $grade = $class['grade'];
        if (! is_int($grade) || $grade < 1 || $grade > 11) {
            throw new ContextSnapshotUnavailable('class_grade_unknown_or_invalid');
        }
        if (! in_array($school['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new ContextSnapshotUnavailable('school_timezone_invalid');
        }
        $this->range($year);
        usort($terms, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        $selected = array_values(array_filter($terms, static fn (array $term): bool => $term['id'] === $selection->termId));
        if (count($selected) !== 1) {
            throw new ContextSnapshotUnavailable('term_absent_or_ambiguous');
        }
        $term = $selected[0];
        foreach ($terms as $candidate) {
            if ($candidate['school_id'] !== $selection->schoolId || $candidate['academic_year_id'] !== $selection->academicYearId) {
                throw new ContextSnapshotUnavailable('term_scope_mismatch');
            }
            $this->range($candidate);
            if (($candidate['grade_from'] === null) !== ($candidate['grade_to'] === null)
                || ($candidate['grade_from'] !== null && (! is_int($candidate['grade_from']) || ! is_int($candidate['grade_to'])
                    || $candidate['grade_from'] < 1 || $candidate['grade_to'] > 11 || $candidate['grade_to'] < $candidate['grade_from']))) {
                throw new ContextSnapshotUnavailable('term_grade_range_invalid');
            }
            if ($candidate['starts_on'] < $year['starts_on'] || $candidate['ends_on'] > $year['ends_on']) {
                throw new ContextSnapshotUnavailable('term_outside_year');
            }
        }
        if (! $this->applies($term, $grade)) {
            throw new ContextSnapshotUnavailable('term_grade_mismatch');
        }
        if ($term['term_type'] !== 'quarter' || ! is_int($term['number']) || $term['number'] < 1 || $term['number'] > 4) {
            throw new ContextSnapshotUnavailable('term_scheme_or_number_invalid');
        }
        foreach ($terms as $candidate) {
            if (! $this->applies($candidate, $grade) || $candidate['id'] === $term['id']) {
                continue;
            }
            if ($candidate['term_type'] !== 'quarter' || $candidate['number'] === $term['number']
                || ($candidate['starts_on'] <= $term['ends_on'] && $candidate['ends_on'] >= $term['starts_on'])) {
                throw new ContextSnapshotUnavailable('term_ambiguous');
            }
            if (! is_int($candidate['number']) || $candidate['number'] < 1 || $candidate['number'] > 4) {
                throw new ContextSnapshotUnavailable('term_scheme_or_number_invalid');
            }
        }
        $applicable = [];
        foreach ($calendar as $day) {
            if ($day['school_id'] !== $selection->schoolId || $day['date'] < $term['starts_on'] || $day['date'] > $term['ends_on']) {
                throw new ContextSnapshotUnavailable('calendar_scope_mismatch');
            }
            if (($day['class_id'] !== null && $day['class_id'] !== $selection->classId)
                || ($day['grade'] !== null && $day['grade'] !== $grade)) {
                continue;
            }
            if ($day['academic_year_id'] !== $selection->academicYearId) {
                throw new ContextSnapshotUnavailable('calendar_year_mismatch');
            }
            $applicable[] = $day;
        }
        usort($applicable, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        if (new DateTimeImmutable($observedAt) > new DateTimeImmutable($fetchedAt)) {
            throw new ContextSnapshotUnavailable('observation_after_fetch');
        }

        return new ClassTermContext($selection, ['school' => $school, 'class' => $class, 'academic_year' => $year,
            'term' => $term, 'year_terms' => $terms, 'calendar' => $applicable], $observedAt, $fetchedAt);
    }

    /** @param array<string, mixed> $row */
    private function range(array $row): void
    {
        foreach (['starts_on', 'ends_on'] as $field) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $row[$field]);
            if ($date === false || $date->format('Y-m-d') !== $row[$field]) {
                throw new ContextSnapshotUnavailable('context_date_invalid');
            }
        }
        if ($row['ends_on'] <= $row['starts_on']) {
            throw new ContextSnapshotUnavailable('context_date_range_invalid');
        }
    }

    /** @param array<string, mixed> $term */
    private function applies(array $term, int $grade): bool
    {
        return ($term['grade_from'] === null || $term['grade_from'] <= $grade)
            && ($term['grade_to'] === null || $term['grade_to'] >= $grade);
    }
}

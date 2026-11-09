<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DateTimeImmutable;

/** Sensitive transient retained projection. No roster intersection, obligations, history closure or authority receipt. */
final readonly class ClassTermGroupMembershipIntervals
{
    public const VERSION = 'schoolorg.class-term-group-membership-intervals.v1';

    public string $revision;

    public array $intervals;

    public function __construct(
        public ClassTermTeachingSnapshot $teaching,
        array $intervals,
        public string $observedAt,
        public string $fetchedAt,
    ) {
        $context = $teaching->context;
        $from = $context->facts['term']['starts_on'];
        $to = $context->facts['term']['ends_on'];
        $groups = array_column($teaching->groups, null, 'id');
        $ids = [];
        $episodes = [];
        foreach ($intervals as $row) {
            foreach (['id', 'school_id', 'group_id', 'student_id'] as $key) {
                if (! is_string($row[$key] ?? null) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $row[$key]) !== 1) {
                    throw new GroupMembershipIntervalsUnavailable('membership_identity_invalid');
                }
            }
            $group = $groups[$row['group_id']] ?? null;
            if ($row['school_id'] !== $context->selection->schoolId || $group === null
                || $group['academic_year_id'] !== $context->selection->academicYearId
                || ! in_array($group['class_id'], [null, $context->selection->classId], true)) {
                throw new GroupMembershipIntervalsUnavailable('membership_scope_mismatch');
            }
            if (isset($ids[$row['id']])) {
                throw new GroupMembershipIntervalsUnavailable('membership_identity_ambiguous');
            }
            $ids[$row['id']] = true;
            foreach (['joined_at', 'left_at'] as $key) {
                $value = $row[$key] ?? null;
                $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
                if (($key === 'joined_at' || $value !== null) && ($date === false || $date->format('Y-m-d') !== $value)) {
                    throw new GroupMembershipIntervalsUnavailable('membership_interval_invalid');
                }
            }
            if (($row['left_at'] !== null && $row['left_at'] <= $row['joined_at'])
                || $row['joined_at'] > $to || ($row['left_at'] !== null && $row['left_at'] <= $from)) {
                throw new GroupMembershipIntervalsUnavailable('membership_interval_invalid');
            }
            $episodes[$row['group_id'].':'.$row['student_id']][] = $row;
        }
        // Q1: exclusivity is per group/student only. Distinct groups remain candidates.
        foreach ($episodes as $rows) {
            usort($rows, fn ($a, $b) => strcmp($a['joined_at'], $b['joined_at']));
            $previous = null;
            foreach ($rows as $row) {
                if ($previous !== null && ($previous['left_at'] === null || $row['joined_at'] < $previous['left_at'])) {
                    throw new GroupMembershipIntervalsUnavailable('membership_intervals_ambiguous');
                }
                $previous = $row;
            }
        }
        if (new DateTimeImmutable($observedAt) > new DateTimeImmutable($fetchedAt)) {
            throw new GroupMembershipIntervalsUnavailable('source_clock_order');
        }
        usort($intervals, fn ($a, $b) => strcmp($a['id'], $b['id']));
        $this->intervals = $intervals;
        $this->revision = self::VERSION.':'.hash('sha256', json_encode([
            'contract' => self::VERSION, 'scope' => $context->selection->ids(),
            'context_revision' => $context->revision, 'teaching_revision' => $teaching->revision,
            'from' => $from, 'to' => $to, 'intervals' => $intervals,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Q2: composite revision in the existing SchoolOrg context slot, without individual rows. */
    public function reportSource(): array
    {
        $source = $this->teaching->context->reportSource();
        $source['existing_port'] = 'ClassTermContextReader.read; ClassTermGroupMembershipIntervalsReader.read';
        $source['source_revision'] = $this->revision;
        $source['observed_at'] = $this->observedAt;
        $source['fetched_at'] = $this->fetchedAt;
        $source['missing_input'] = 'historical_group_teaching_calendar_and_session_closure_missing';
        $source['coverage']['gaps'] = [...$source['coverage']['gaps'],
            'group_membership_opening_baseline_and_change_frontier_missing',
            'historical_teaching_and_group_applicability_missing',
            'dated_roster_intersection_and_obligation_policy_unqualified',
            'cross_class_groups_are_candidates_not_class_eligibility',
        ];

        return $source;
    }
}

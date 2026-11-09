<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use DateTimeImmutable;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Application\Reports\AttendanceReportContextDrafts;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\ClassTermContextMapping;
use SchoolOrg\Application\Reports\ContextSnapshotUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;

/** Synthetic owner projections; actual SQL and tenant proof belongs to the application cases. */
final class ClassTermContextTest extends ServiceTestCase
{
    public function test_maps_owner_labels_and_selected_noncurrent_year_without_promoting_history(): void
    {
        $context = $this->context();
        self::assertSame('Учебная четверть I', $context->facts['term']['name']);
        self::assertFalse($context->facts['academic_year']['is_current']);
        self::assertSame('quarter', $context->reportScope()['term_type']);
        self::assertSame(1, $context->reportScope()['term_number']);
        self::assertSame('partial', $context->reportSource()['completeness']);
        self::assertNull($context->reportSource()['checkpoint']);
        self::assertCount(2, $context->reportSource()['coverage']['gaps']);
        self::assertSame($context->selection->ids(), $context->reportSource()['returned_scope']);
    }

    public function test_revision_is_stable_across_observation_times_and_query_list_order(): void
    {
        $input = $this->input();
        $input['terms'][] = [...$input['terms'][0], 'id' => '019a0000-0000-7000-8000-000000000006',
            'number' => 2, 'starts_on' => '2025-11-01', 'ends_on' => '2025-12-31'];
        $a = $this->context($input);
        $input['observedAt'] = '2026-11-05T16:01:00.000000Z';
        $input['fetchedAt'] = '2026-11-05T16:01:01.000000Z';
        $input['terms'] = array_reverse($input['terms']);
        $b = $this->context($input);
        self::assertSame($a->revision, $b->revision);
        self::assertNotSame($a->reportSource(), $b->reportSource());
        $drafts = new AttendanceReportDrafts;
        $one = $drafts->prepareObservedContext($a, $a->selection->classId, $a->selection->schoolId);
        $two = $drafts->prepareObservedContext($b, $a->selection->classId, $a->selection->schoolId);
        self::assertNotSame($one['source_binding_sha256'], $two['source_binding_sha256']);
        self::assertNotSame($one['document']['content_sha256'], $two['document']['content_sha256']);
    }

    public static function invalidMapping(): array
    {
        return [
            ['year', 'starts_on', '2025-02-30', 'context_date_invalid'],
            ['year', 'ends_on', '2025-09-01', 'context_date_range_invalid'],
            ['term', 'ends_on', '2025-09-01', 'context_date_range_invalid'],
            ['term', 'ends_on', '2025-08-31', 'context_date_range_invalid'],
            ['term', 'starts_on', '2025-09-31', 'context_date_invalid'],
            ['term', 'grade_from', 12, 'term_grade_range_invalid'],
            ['term', 'grade_from', 1, 'term_grade_range_invalid'],
            ['term', 'school_id', '019a0000-0000-7000-8000-000000000099', 'term_scope_mismatch'],
            ['class', 'academic_year_id', '019a0000-0000-7000-8000-000000000099', 'context_scope_mismatch'],
        ];
    }

    #[DataProvider('invalidMapping')]
    public function test_rejects_invalid_projection_before_snapshot_creation(string $row, string $field, mixed $value, string $reason): void
    {
        $input = $this->input();
        if ($row === 'term') {
            $input['terms'][0][$field] = $value;
        } else {
            $input[$row][$field] = $value;
        }
        $this->expectException(ContextSnapshotUnavailable::class);
        $this->expectExceptionMessage($reason);
        $this->context($input);
    }

    public function test_observation_after_fetch_is_rejected_and_invalid_selection_never_becomes_a_fact(): void
    {
        $input = $this->input();
        $input['observedAt'] = '2026-11-05T16:00:02Z';
        try {
            $this->context($input);
            self::fail('Expected clock order refusal.');
        } catch (ContextSnapshotUnavailable $failure) {
            self::assertSame('observation_after_fetch', $failure->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        new ClassTermSelection('request-label', 'class', 'current-year', 'calendar-Q1');
    }

    public static function dependencies(): array
    {
        return [['school', 'name', 'Corrected school'], ['school', 'timezone', 'UTC'],
            ['school', 'updated_at', '2026-11-05T15:59:00.000000Z'], ['class', 'name', '7Б'],
            ['year', 'name', '2025/26 corrected'], ['year', 'is_current', true]];
    }

    #[DataProvider('dependencies')]
    public function test_revision_binds_owner_metadata(string $row, string $field, mixed $value): void
    {
        $input = $this->input();
        $before = $this->context($input);
        $input[$row][$field] = $value;
        self::assertNotSame($before->revision, $this->context($input)->revision);
    }

    public function test_term_candidates_and_applicable_calendar_membership_are_revision_dependencies(): void
    {
        $input = $this->input();
        $before = $this->context($input);
        $input['terms'][0]['name'] = 'Corrected term';
        $termChanged = $this->context($input);
        self::assertNotSame($before->revision, $termChanged->revision);
        $input['terms'][] = [...$input['terms'][0], 'id' => '019a0000-0000-7000-8000-000000000006',
            'number' => 2, 'starts_on' => '2025-11-01', 'ends_on' => '2025-12-31'];
        self::assertNotSame($termChanged->revision, $this->context($input)->revision);
        $day = ['id' => '019a0000-0000-7000-8000-000000000005', 'school_id' => $input['selection']->schoolId,
            'academic_year_id' => $input['selection']->academicYearId, 'date' => '2025-10-01', 'day_type' => 'holiday',
            'grade' => null, 'class_id' => null, 'moved_from_weekday' => null, 'updated_at' => null];
        $input['calendar'] = [$day];
        $withDay = $this->context($input);
        self::assertCount(1, $withDay->facts['calendar']);
        $input['calendar'][0]['grade'] = 8;
        self::assertSame([], $this->context($input)->facts['calendar']);
        self::assertNotSame($withDay->revision, $this->context($input)->revision);
    }

    public function test_native_consumer_reads_exact_selection_and_stays_diagnostic(): void
    {
        $context = $this->context();
        $reader = $this->createMock(ClassTermContextReader::class);
        $reader->expects(self::once())->method('read')->with($context->selection, $context->revision)->willReturn($context);
        $drafts = new AttendanceReportDrafts;
        $result = (new AttendanceReportContextDrafts($reader, $drafts))->prepare($context->selection,
            $context->selection->classId, $context->selection->schoolId, $context->revision);
        self::assertSame($context->selection, $result['selected']);
        self::assertSame($context, $result['context']);
        $document = $result['document'];
        self::assertSame('owner_observation', $document['evidence_kind']);
        self::assertSame($context->revision, $document['sources']['context']['source_revision']);
        self::assertSame('missing', $document['sources']['roster']['availability']);
        self::assertSame('missing', $document['sources']['attendance']['availability']);
        self::assertSame([null], array_values(array_unique($document['counts'], SORT_REGULAR)));
        $preview = $drafts->preview($document, new DateTimeImmutable('2026-11-06T00:00:00Z'));
        self::assertFalse($preview->confirmable);
        foreach (['school_report_admission_unavailable', 'class_term_source_read_unqualified',
            'context_source_incomplete_or_not_current', 'processing_basis_ref_missing', 'retention_policy_revision_missing'] as $blocker) {
            self::assertContains($blocker, $preview->blockers);
        }
        $next = $drafts->revise($document, 1, $context->selection->schoolId, ['author_assertions' => []]);
        self::assertSame($document['sources'], $next['sources']);
        self::assertSame(2, $next['document']['revision']);
    }

    public function test_consumer_propagates_failure_without_reusing_an_old_observation(): void
    {
        $context = $this->context();
        $reader = $this->createMock(ClassTermContextReader::class);
        $reader->expects(self::once())->method('read')->willThrowException(new ContextSnapshotUnavailable('context_changed'));
        $this->expectExceptionMessage('context_changed');
        (new AttendanceReportContextDrafts($reader, new AttendanceReportDrafts))->prepare($context->selection,
            $context->selection->classId, $context->selection->schoolId, $context->revision);
    }

    private function context(?array $input = null): ClassTermContext
    {
        return (new ClassTermContextMapping)->map(...($input ?? $this->input()));
    }

    private function input(): array
    {
        $selection = new ClassTermSelection('019a0000-0000-7000-8000-000000000001', '019a0000-0000-7000-8000-000000000002',
            '019a0000-0000-7000-8000-000000000003', '019a0000-0000-7000-8000-000000000004');

        return ['selection' => $selection,
            'school' => ['id' => $selection->schoolId, 'name' => 'Школа', 'timezone' => 'Europe/Astrakhan', 'is_active' => true, 'updated_at' => null],
            'class' => ['id' => $selection->classId, 'school_id' => $selection->schoolId, 'academic_year_id' => $selection->academicYearId,
                'name' => '7А', 'grade' => 7, 'is_active' => true, 'updated_at' => null],
            'year' => ['id' => $selection->academicYearId, 'school_id' => $selection->schoolId, 'name' => '2025/26',
                'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'is_current' => false, 'updated_at' => null],
            'terms' => [['id' => $selection->termId, 'school_id' => $selection->schoolId, 'academic_year_id' => $selection->academicYearId,
                'term_type' => 'quarter', 'number' => 1, 'name' => 'Учебная четверть I', 'grade_from' => null, 'grade_to' => null,
                'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31', 'updated_at' => null]],
            'calendar' => [], 'observedAt' => '2026-11-05T16:00:00.000000Z', 'fetchedAt' => '2026-11-05T16:00:01.000000Z'];
    }
}

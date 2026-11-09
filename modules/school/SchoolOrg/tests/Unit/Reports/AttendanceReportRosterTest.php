<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use Contingent\Contracts\ClassRosterIntervals;
use Contingent\Contracts\ClassRosterIntervalsReader;
use DateTimeImmutable;
use Edufy\Testing\ServiceTestCase;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\AttendanceReportRosterDrafts;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;

/** Synthetic DTOs; positive source admission and actual SQL have separate owning application tests. */
final class AttendanceReportRosterTest extends ServiceTestCase
{
    private function context(): ClassTermContext
    {
        $f = json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/AttendanceReports/draft-missing.json'), true, flags: JSON_THROW_ON_ERROR)['scope'];

        return new ClassTermContext(new ClassTermSelection($f['school_id'], $f['class_id'], $f['academic_year_id'], $f['term_id']),
            ['school' => ['timezone' => $f['timezone']], 'class' => ['grade' => $f['grade']],
                'term' => ['term_type' => 'quarter', 'number' => $f['term_number'], 'starts_on' => $f['starts_on'], 'ends_on' => $f['ends_on']]],
            '2026-11-05T17:00:00Z', '2026-11-05T17:00:01Z');
    }

    public function test_native_consumer_binds_exact_sources_and_never_copies_individual_intervals_to_document(): void
    {
        $context = $this->context();
        $student = '019a0000-0000-7000-8000-000000000090';
        $roster = new ClassRosterIntervals($context, [['student_id' => $student]], 'synthetic-roster-revision',
            '2026-11-05T17:00:02Z', '2026-11-05T17:00:03Z');
        $contexts = $this->createMock(ClassTermContextReader::class);
        $contexts->expects(self::once())->method('read')->with($context->selection, $context->revision)->willReturn($context);
        $rosters = $this->createMock(ClassRosterIntervalsReader::class);
        $rosters->expects(self::once())->method('read')->with($context, $context->selection->schoolId, $roster->revision)->willReturn($roster);
        $core = new AttendanceReportDrafts;
        $result = (new AttendanceReportRosterDrafts($contexts, $rosters, $core))->prepare($context->selection,
            $context->selection->classId, $context->selection->schoolId, $context->revision, $roster->revision);
        self::assertSame($context->selection, $result['selected']);
        self::assertStringNotContainsString($student, json_encode($result['document'], JSON_THROW_ON_ERROR));
        self::assertSame('partial', $result['document']['sources']['roster']['completeness']);
        self::assertSame('partial', $result['document']['sources']['context']['completeness']);
        self::assertSame('missing', $result['document']['sources']['attendance']['availability']);
        self::assertSame([null], array_values(array_unique($result['document']['counts'], SORT_REGULAR)));
        $preview = $core->preview($result['document'], new DateTimeImmutable('2026-11-06T00:00:00Z'));
        self::assertFalse($preview->confirmable);
        self::assertContains('school_report_admission_unavailable', $preview->blockers);
        self::assertContains('roster_source_incomplete_or_not_current', $preview->blockers);
        self::assertNull($result['document']['policy_inputs']['processing_basis_ref']);
    }

    public function test_pure_mapping_rejects_different_context_binding(): void
    {
        $context = $this->context();
        $other = new ClassTermContext($context->selection, [...$context->facts, 'calendar' => []], $context->observedAt, $context->fetchedAt);
        $roster = new ClassRosterIntervals($other, [], 'synthetic', '2026-11-05T17:00:02Z', '2026-11-05T17:00:03Z');
        $this->expectException(InvalidAttendanceReport::class);
        (new AttendanceReportDrafts)->prepareObservedRoster($context, $roster, $context->selection->classId, $context->selection->schoolId);
    }

    public function test_default_admission_cannot_be_opened_by_actor_or_dto_fields(): void
    {
        $this->expectExceptionMessage('report_roster_read_admission_unavailable');
        app(AttendanceRosterReadAdmission::class)->assertCurrent($this->context()->selection->schoolId, $this->context());
    }
}

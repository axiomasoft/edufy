<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use DateTimeImmutable;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\AttendanceReportSessionDrafts;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ClassTermSessionInventory;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;

/** Synthetic source DTOs only; actual owning SQL/admission fixtures are tested separately. */
final class AttendanceReportSessionTest extends ServiceTestCase
{
    private function context(): ClassTermContext
    {
        $scope = json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/AttendanceReports/draft-missing.json'), true, flags: JSON_THROW_ON_ERROR)['scope'];

        return new ClassTermContext(new ClassTermSelection($scope['school_id'], $scope['class_id'], $scope['academic_year_id'], $scope['term_id']),
            ['school' => ['timezone' => $scope['timezone']], 'class' => ['grade' => $scope['grade']], 'term' => ['term_type' => 'quarter', 'number' => $scope['term_number'], 'starts_on' => $scope['starts_on'], 'ends_on' => $scope['ends_on']]],
            '2026-11-05T17:00:00Z', '2026-11-05T17:00:01Z');
    }

    private function inventory(ClassTermContext $context, string $change = ''): ClassTermSessionInventory
    {
        return new ClassTermSessionInventory($change === 'selection' ? new ClassTermSelection($context->selection->classId, $context->selection->schoolId, $context->selection->academicYearId, $context->selection->termId) : $context->selection,
            $change === 'revision' ? 'wrong-context' : $context->revision, 'synthetic-teaching',
            $change === 'date' ? '2020-01-01' : $context->facts['term']['starts_on'], $context->facts['term']['ends_on'],
            [['id' => 'private-synthetic-session']], [], [], '2026-11-05T17:00:02Z', '2026-11-05T17:00:03Z');
    }

    public function test_consumer_uses_exact_revisions_preserves_selected_intent_and_copies_only_source_envelope(): void
    {
        $context = $this->context();
        $inventory = $this->inventory($context);
        $contexts = $this->createMock(ClassTermContextReader::class);
        $contexts->expects(self::once())->method('read')->with($context->selection, $context->revision)->willReturn($context);
        $sessions = $this->createMock(ClassTermSessionInventoryReader::class);
        $sessions->expects(self::once())->method('read')->with($context, $context->selection->schoolId, $inventory->revision)->willReturn($inventory);
        $core = new AttendanceReportDrafts;
        $result = (new AttendanceReportSessionDrafts($contexts, $sessions, $core))->prepare($context->selection, $context->selection->classId, $context->selection->schoolId, $context->revision, $inventory->revision);
        self::assertSame($context->selection, $result['selected']);
        self::assertSame($inventory, $result['inventory']);
        $draft = $result['document'];
        self::assertSame($inventory->revision, $draft['sources']['attendance']['source_revision']);
        self::assertSame('partial', $draft['sources']['attendance']['completeness']);
        self::assertSame('partial', $draft['sources']['context']['completeness']);
        self::assertSame('missing', $draft['sources']['roster']['availability']);
        self::assertStringNotContainsString('private-synthetic-session', json_encode($draft, JSON_THROW_ON_ERROR));
        self::assertSame([null], array_values(array_unique($draft['counts'], SORT_REGULAR)));
        self::assertSame('incomplete', $draft['metric']['status']);
        self::assertFalse($core->preview($draft, new DateTimeImmutable('now'))->confirmable);
        self::assertNull($draft['school_approval']);
        self::assertNull($draft['files_export']);
    }

    public static function changes(): array
    {
        return [['selection'], ['revision'], ['date']];
    }

    #[DataProvider('changes')]
    public function test_pure_mapping_rejects_wrong_binding(string $change): void
    {
        $context = $this->context();
        $this->expectException(InvalidAttendanceReport::class);
        (new AttendanceReportDrafts)->prepareObservedSessions($context, $this->inventory($context, $change), $context->selection->classId, $context->selection->schoolId);
    }

    public function test_default_session_admission_is_independent_and_unavailable(): void
    {
        $this->expectExceptionMessage('report_session_read_admission_unavailable');
        app(AttendanceSessionReadAdmission::class)->assertCurrent($this->context()->selection->schoolId, $this->context());
    }
}

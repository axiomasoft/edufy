<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Reporting;

use Contingent\Tests\Support\RosterAdmissionFixture;
use Contingent\Tests\Support\RosterWorld;
use DateTimeImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use SchoolOrg\Application\Reports\AttendanceReportContextDrafts;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\AttendanceReportRosterDrafts;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\ClassRosterIntervalsReader;

final class AttendanceReportRosterConsumerTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_actual_owner_consumer_binds_sources_and_keeps_individual_intervals_out_of_draft(): void
    {
        $world = RosterWorld::create();
        $student = (string) Str::uuid();
        $actor = (string) Str::uuid();
        $world->schoolEpisode($student, left: '2025-10-01');
        $row = $world->classEpisode($student, left: '2025-10-01');
        $admission = new RosterAdmissionFixture;
        app()->instance(AttendanceRosterReadAdmission::class, $admission);
        $result = $world->tenant(fn () => app(AttendanceReportRosterDrafts::class)->prepare(
            $world->context->selection, (string) Str::uuid(), $actor, $world->context->revision));
        $document = $result['document'];
        self::assertSame($world->context->selection, $result['selected']);
        self::assertSame('owner_observation', $document['evidence_kind']);
        self::assertSame('ClassRosterIntervalsReader.read', $document['sources']['roster']['existing_port']);
        self::assertSame('partial', $document['sources']['roster']['completeness']);
        self::assertSame('partial', $document['sources']['context']['completeness']);
        self::assertSame('missing', $document['sources']['attendance']['availability']);
        self::assertStringNotContainsString($student, json_encode($document, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($row->id, json_encode($document, JSON_THROW_ON_ERROR));
        self::assertSame([null], array_values(array_unique($document['counts'], SORT_REGULAR)));
        self::assertSame('incomplete', $document['metric']['status']);
        self::assertFalse(app(AttendanceReportDrafts::class)->preview($document, new DateTimeImmutable('now'))->confirmable);
        self::assertNull($document['school_approval']);
        self::assertNull($document['files_export']);
        self::assertCount(2, $admission->calls);
        $source = $world->tenant(fn () => app(ClassRosterIntervalsReader::class)->read($world->context, $actor));
        self::assertSame([$student], array_column($source->intervals, 'student_id'));
        self::assertSame($source->revision, $document['sources']['roster']['source_revision']);
    }

    public function test_real_source_admission_remains_unavailable_while_metadata_diagnostic_still_works(): void
    {
        $world = RosterWorld::create();
        $actor = (string) Str::uuid();
        $metadata = $world->tenant(fn () => app(AttendanceReportContextDrafts::class)->prepare($world->context->selection, (string) Str::uuid(), $actor));
        self::assertSame('missing', $metadata['document']['sources']['roster']['availability']);
        $this->expectExceptionMessage('report_roster_read_admission_unavailable');
        $world->tenant(fn () => app(AttendanceReportRosterDrafts::class)->prepare($world->context->selection, (string) Str::uuid(), $actor));
    }
}

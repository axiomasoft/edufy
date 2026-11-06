<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Reporting;

use DateTimeImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Journal\Tests\Support\SessionAdmissionFixture;
use Journal\Tests\Support\SessionInventoryWorld;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\AttendanceReportSessionDrafts;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;

final class AttendanceReportSessionConsumerTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_native_consumer_calls_actual_journal_binding_and_keeps_counts_incomplete(): void
    {
        $world = SessionInventoryWorld::create();
        $row = $world->session();
        $fixture = new SessionAdmissionFixture;
        app()->instance(AttendanceSessionReadAdmission::class, $fixture);
        $result = $world->tenant(fn () => app(AttendanceReportSessionDrafts::class)->prepare($world->context->selection, (string) Str::uuid(), (string) Str::uuid(), $world->context->revision));
        $draft = $result['document'];
        self::assertSame($world->context->selection->ids(), $result['selected']->ids());
        self::assertSame([$row->id], array_column($result['inventory']->sessions, 'id'));
        self::assertSame($result['inventory']->revision, $draft['sources']['attendance']['source_revision']);
        self::assertSame('partial', $draft['sources']['attendance']['completeness']);
        self::assertSame('missing', $draft['sources']['roster']['availability']);
        self::assertSame([null], array_values(array_unique($draft['counts'], SORT_REGULAR)));
        self::assertStringNotContainsString($row->id, json_encode($draft, JSON_THROW_ON_ERROR));
        self::assertFalse(app(AttendanceReportDrafts::class)->preview($draft, new DateTimeImmutable('now'))->confirmable);
        self::assertNull($draft['school_approval']);
        self::assertNull($draft['files_export']);
        self::assertSame(6, $fixture->calls);
    }

    public function test_actual_native_consumer_default_admission_is_closed(): void
    {
        $world = SessionInventoryWorld::create();
        $world->session();
        $this->expectExceptionMessage('report_session_read_admission_unavailable');
        $world->tenant(fn () => app(AttendanceReportSessionDrafts::class)->prepare($world->context->selection, (string) Str::uuid(), (string) Str::uuid()));
    }
}

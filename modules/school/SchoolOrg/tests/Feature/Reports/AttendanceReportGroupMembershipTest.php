<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Reports;

use DateTimeImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\AttendanceReportGroupMembershipDrafts;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Tests\Support\GroupMembershipAdmissionFixture;
use SchoolOrg\Tests\Support\GroupMembershipWorld;

final class AttendanceReportGroupMembershipTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_actual_native_consumer_binds_composite_context_and_keeps_individuals_out_of_document(): void
    {
        $world = GroupMembershipWorld::create();
        $group = $world->group(['class_id' => null, 'kind' => 'stream', 'is_active' => false]);
        $row = $world->episode($group);
        $admission = new GroupMembershipAdmissionFixture;
        app()->instance(AttendanceGroupMembershipReadAdmission::class, $admission);
        // Session/roster admissions keep their real unavailable bindings: this source is independent.
        $result = $world->tenant(fn () => app(AttendanceReportGroupMembershipDrafts::class)->prepare(
            $world->context->selection, (string) Str::uuid(), (string) Str::uuid(), $world->context->revision));
        $document = $result['document'];
        self::assertSame($world->context->selection, $result['selected']);
        self::assertSame($result['memberships']->revision, $document['sources']['context']['source_revision']);
        self::assertNotSame($world->context->revision, $document['sources']['context']['source_revision']);
        self::assertCount(1, $result['memberships']->intervals);
        foreach ([$group->id, $row->id, $row->student_id] as $privateId) {
            self::assertStringNotContainsString($privateId, json_encode($document, JSON_THROW_ON_ERROR));
        }
        self::assertSame('partial', $document['sources']['context']['completeness']);
        self::assertSame('missing', $document['sources']['roster']['availability']);
        self::assertSame('missing', $document['sources']['attendance']['availability']);
        self::assertSame([null], array_values(array_unique($document['counts'], SORT_REGULAR)));
        self::assertFalse(app(AttendanceReportDrafts::class)->preview($document, new DateTimeImmutable('now'))->confirmable);
        self::assertNull($document['school_approval']);
        self::assertNull($document['files_export']);
        self::assertCount(3, $admission->calls);
    }

    public function test_actual_native_consumer_defaults_unavailable(): void
    {
        $world = GroupMembershipWorld::create();
        $this->expectExceptionMessage('report_group_membership_read_admission_unavailable');
        $world->tenant(fn () => app(AttendanceReportGroupMembershipDrafts::class)->prepare(
            $world->context->selection, (string) Str::uuid(), (string) Str::uuid()));
    }
}

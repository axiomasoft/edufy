<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use DateTimeImmutable;
use Edufy\Testing\ServiceTestCase;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\AttendanceReportGroupMembershipDrafts;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Tests\Support\GroupMembershipSamples as Samples;

final class AttendanceReportGroupMembershipTest extends ServiceTestCase
{
    public function test_consumer_passes_exact_intent_and_revisions_and_document_contains_envelope_only(): void
    {
        $context = Samples::context();
        $source = new ClassTermGroupMembershipIntervals(Samples::teaching(), [Samples::row()], '2026-11-06T00:00:04Z', '2026-11-06T00:00:05Z');
        $contexts = $this->createMock(ClassTermContextReader::class);
        $contexts->expects(self::once())->method('read')->with($context->selection, $context->revision)->willReturn($context);
        $members = $this->createMock(ClassTermGroupMembershipIntervalsReader::class);
        $members->expects(self::once())->method('read')->with($context, Samples::id(20), $source->revision, $source->teaching->revision)->willReturn($source);
        $core = new AttendanceReportDrafts;
        $result = (new AttendanceReportGroupMembershipDrafts($contexts, $members, $core))->prepare(
            $context->selection, Samples::id(21), Samples::id(20), $context->revision, $source->revision, $source->teaching->revision);
        self::assertSame($context->selection, $result['selected']);
        self::assertSame($source, $result['memberships']);
        $document = $result['document'];
        self::assertSame($source->reportSource(), $document['sources']['context']);
        self::assertSame(['context', 'roster', 'attendance'], array_keys($document['sources']));
        foreach ([1, 2, 3, 4] as $id) {
            self::assertStringNotContainsString(Samples::id($id), json_encode($document, JSON_THROW_ON_ERROR));
        }
        self::assertSame([null], array_values(array_unique($document['counts'], SORT_REGULAR)));
        self::assertSame('incomplete', $document['metric']['status']);
        self::assertFalse($core->preview($document, new DateTimeImmutable('now'))->confirmable);
        self::assertNull($document['school_approval']);
        self::assertNull($document['files_export']);
    }

    public function test_wrong_context_is_rejected_and_membership_correction_changes_document_binding(): void
    {
        $context = Samples::context();
        $core = new AttendanceReportDrafts;
        $one = new ClassTermGroupMembershipIntervals(Samples::teaching(), [Samples::row()], '2026-11-06T00:00:04Z', '2026-11-06T00:00:05Z');
        $two = new ClassTermGroupMembershipIntervals(Samples::teaching(), [], $one->observedAt, $one->fetchedAt);
        $a = $core->prepareObservedGroupMemberships($context, $one, Samples::id(21), Samples::id(20));
        $b = $core->prepareObservedGroupMemberships($context, $two, Samples::id(21), Samples::id(20));
        self::assertNotSame($a['source_binding_sha256'], $b['source_binding_sha256']);
        self::assertNotSame($a['document']['content_sha256'], $b['document']['content_sha256']);
        $this->expectException(InvalidAttendanceReport::class);
        $core->prepareObservedGroupMemberships(Samples::context(['name' => 'Changed context']), $one, Samples::id(21), Samples::id(20));
    }

    public function test_default_group_membership_admission_is_unavailable(): void
    {
        $this->expectExceptionMessage('report_group_membership_read_admission_unavailable');
        app(AttendanceGroupMembershipReadAdmission::class)->assertCurrent(Samples::id(20), Samples::context());
    }
}

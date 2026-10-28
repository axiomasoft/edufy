<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * Issuance publishes moderation.sanction.issued v1 and v2. Staff membership effects belong to the School
 * consumer of those events; school admins / platform moderators come from the scripted owner doubles.
 */
final class Fsm21SanctionTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    private string $schoolA;

    private string $schoolB;

    private string $teacher;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptOwners();
        $this->schoolA = $this->uuid();
        $this->schoolB = $this->uuid();
        $this->teacher = $this->uuid();
        $this->reviewer = $this->uuid();
        $this->school->addStaff($this->schoolA, $this->teacher)->addReviewer($this->schoolA, $this->reviewer);
        $this->school->addStaff($this->schoolB, $this->teacher);
        $this->policy('school', $this->schoolA);
        $this->policy('school', $this->schoolB);
        $this->policy('platform', null);
    }

    public function test_ac1_teaching_suspension_publishes_issued_events_then_expires(): void
    {
        $this->inSchool($this->schoolA, function (): void {
            $reportId = $this->openAndReview();
            app(ComplaintProcess::class)->fire(
                edge: 'sanctions.resolve_with_sanction',
                reportId: $reportId,
                payload: ['user_id' => $this->teacher, 'kind' => SanctionKind::TeachingSuspension->value, 'ends_at' => now('UTC')->subMinute()],
                actorId: $this->reviewer,
            );
            $sanctionId = (string) Sanction::query()->where('report_id', $reportId)->value('id');
            $this->assertIssued($sanctionId, SanctionKind::TeachingSuspension->value, $this->schoolA);
            self::assertSame('expired', app(SanctionProcess::class)->fire(edge: 'sanctions.expire', sanctionId: $sanctionId, payload: [], actorId: null));
        });
    }

    public function test_ac4_school_reviewer_cannot_issue_platform_ban(): void
    {
        $this->inSchool($this->schoolA, function (): void {
            $reportId = $this->openAndReview();
            $this->rejected(fn () => app(ComplaintProcess::class)->fire(
                edge: 'sanctions.resolve_with_sanction',
                reportId: $reportId,
                payload: ['user_id' => $this->teacher, 'kind' => SanctionKind::PlatformBan->value],
                actorId: $this->reviewer,
            ));
        });
    }

    public function test_ac5_multi_school_isolation(): void
    {
        $this->inSchool($this->schoolA, function (): void {
            $reportId = $this->openAndReview();
            app(ComplaintProcess::class)->fire(
                edge: 'sanctions.resolve_with_sanction',
                reportId: $reportId,
                payload: ['user_id' => $this->teacher, 'kind' => SanctionKind::TeachingSuspension->value],
                actorId: $this->reviewer,
            );
            $sanctionId = (string) Sanction::query()->where('report_id', $reportId)->value('id');
            $this->assertIssued($sanctionId, SanctionKind::TeachingSuspension->value, $this->schoolA);
        });
        $this->inSchool($this->schoolB, fn (): mixed => self::assertSame(0, Sanction::query()->count()));
    }

    public function test_platform_ban_publishes_issued_events_without_a_school(): void
    {
        $moderator = $this->uuid();
        $this->school->platformModerators[] = $moderator;
        $this->school->addStaff($this->schoolA, $moderator);
        $this->inSchool($this->schoolA, function () use ($moderator): void {
            $reportId = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolA, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
            app(ComplaintProcess::class)->fire(edge: 'sanctions.take_in_review', reportId: $reportId, payload: [], actorId: $this->reviewer);
            app(ComplaintProcess::class)->fire(
                edge: 'sanctions.resolve_with_sanction',
                reportId: $reportId,
                payload: ['user_id' => $this->teacher, 'kind' => SanctionKind::PlatformBan->value],
                actorId: $moderator,
            );
        });
        $this->inPlatform(function (): void {
            $sanctionId = (string) Sanction::query()->where('user_id', $this->teacher)->value('id');
            self::assertNotSame('', $sanctionId);
            self::assertNull(Sanction::query()->whereKey($sanctionId)->value('school_id'));
            $this->assertIssued($sanctionId, SanctionKind::PlatformBan->value, null);
        });
    }

    private function openAndReview(): string
    {
        $id = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolA, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
        app(ComplaintProcess::class)->fire(edge: 'sanctions.take_in_review', reportId: $id, payload: [], actorId: $this->reviewer);

        return $id;
    }

    private function assertIssued(string $sanctionId, string $kind, ?string $schoolId): void
    {
        $payloads = [];
        foreach ([1, 2] as $version) {
            $rows = DB::table('carrier_outbox')->where('name', 'moderation.sanction.issued')->where('schema_version', $version)
                ->where('payload->sanction_id', $sanctionId)->get();
            self::assertCount(1, $rows, 'moderation.sanction.issued v'.$version);
            $payloads[$version] = json_decode((string) $rows->first()->payload, true, flags: JSON_THROW_ON_ERROR);
        }
        $v1 = ['sanction_id' => $sanctionId, 'user_id' => $this->teacher, 'kind' => $kind];
        if ($schoolId !== null) {
            $v1['school_id'] = $schoolId;
        }
        self::assertEquals($v1, $payloads[1]);
        self::assertEquals([
            'sanction_id' => $sanctionId,
            'user_id' => $this->teacher,
            'school_id' => $schoolId,
            'scope' => $schoolId === null ? 'platform' : 'school',
            'kind' => $kind,
            'sanction_status' => 'active',
            'sanction_revision' => 1,
        ], $payloads[2]);
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected rejection.');
        } catch (LogicException) {
            self::assertTrue(true);

            return;
        }

        self::fail('Expected rejection.');
    }
}

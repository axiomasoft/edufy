<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * C5.1: staff membership effects are asserted on the scripted School owner (PlatformBanStaffMembership port) instead
 * of SchoolStaff rows; school admins / platform moderators come from the scripted Identity owner. Assertions kept.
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
        $this->installCanonicalReferenceStub();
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

    public function test_ac1_teaching_suspension_and_expire_restores_membership(): void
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
            self::assertFalse($this->school->active($this->schoolA, $this->teacher));
            self::assertSame('expired', app(SanctionProcess::class)->fire(edge: 'sanctions.expire', sanctionId: $sanctionId, payload: [], actorId: null));
            self::assertTrue($this->school->active($this->schoolA, $this->teacher));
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
        });
        self::assertFalse($this->school->active($this->schoolA, $this->teacher));
        self::assertTrue($this->school->active($this->schoolB, $this->teacher));
        $this->inSchool($this->schoolB, fn (): mixed => self::assertSame(0, Sanction::query()->count()));
    }

    public function test_platform_ban_deactivates_all_schools(): void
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
        self::assertFalse($this->school->active($this->schoolA, $this->teacher));
        self::assertFalse($this->school->active($this->schoolB, $this->teacher));
        $this->inPlatform(function (): void {
            self::assertNull(Sanction::query()->where('user_id', $this->teacher)->value('school_id'));
        });
    }

    private function openAndReview(): string
    {
        $id = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolA, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
        app(ComplaintProcess::class)->fire(edge: 'sanctions.take_in_review', reportId: $id, payload: [], actorId: $this->reviewer);

        return $id;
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

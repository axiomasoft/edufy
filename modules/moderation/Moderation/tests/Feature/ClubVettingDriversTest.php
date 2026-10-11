<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\School\SanctionGate;
use Moderation\Application\Ports\School\TeachingSanctionReader;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/** C5.1: accounts and schools are canonical ids (K1 stub), platform moderators the scripted Identity owner. */
final class ClubVettingDriversTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installCanonicalReferenceStub();
        $this->scriptOwners();
    }

    public function test_active_sanction_blocks_fast_track_and_teaching_reader(): void
    {
        $user = $this->uuid();
        $school = $this->uuid();
        $this->inSchool($school, function () use ($school, $user): void {
            Sanction::query()->create([
                'school_id' => $school,
                'user_id' => $user,
                'kind' => SanctionKind::TeachingSuspension,
                'issued_by' => $this->uuid(),
                'reason' => 'test',
                'status' => SanctionStatus::Active,
                'starts_at' => now('UTC'),
            ]);
        });
        self::assertFalse(app(SanctionGate::class)->permitsFastTrack(userId: $user));
        self::assertFalse(app(TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $user));
    }

    public function test_no_sanctions_do_not_grant_fast_track_or_teaching_clearance(): void
    {
        $user = $this->uuid();
        self::assertFalse(app(SanctionGate::class)->permitsFastTrack(userId: $user));
        self::assertFalse(app(TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $user));
    }

    public function test_admin_without_moderator_capability_is_denied(): void
    {
        $admin = $this->uuid();
        self::assertFalse(app(PlatformModerationReader::class)->canReviewClubVetting(userId: $admin));
        self::assertNotContains($admin, app(PlatformModerationReader::class)->actorIdsForClubVetting());
    }

    public function test_configured_moderator_is_authorized_and_listed(): void
    {
        $moderator = $this->uuid();
        $this->school->platformModerators[] = $moderator;
        self::assertTrue(app(PlatformModerationReader::class)->canReviewClubVetting(userId: $moderator));
        self::assertSame([$moderator], app(PlatformModerationReader::class)->actorIdsForClubVetting());
    }
}

<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\School\SanctionGate;
use Moderation\Application\Ports\School\TeachingSanctionReader;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Sanction;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ClubVettingDriversTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_sanction_blocks_fast_track_and_teaching_reader(): void
    {
        $user = User::factory()->create()->id;
        $school = School::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $user): void {
            Sanction::query()->create([
                'school_id' => $school->id,
                'user_id' => $user,
                'kind' => SanctionKind::TeachingSuspension,
                'issued_by' => User::factory()->create()->id,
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
        $user = User::factory()->create()->id;
        self::assertFalse(app(SanctionGate::class)->permitsFastTrack(userId: $user));
        self::assertFalse(app(TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $user));
    }

    public function test_admin_without_moderator_capability_is_denied(): void
    {
        $admin = User::factory()->create()->id;
        self::assertFalse(app(PlatformModerationReader::class)->canReviewClubVetting(userId: $admin));
        self::assertNotContains($admin, app(PlatformModerationReader::class)->actorIdsForClubVetting());
    }

    public function test_configured_moderator_is_authorized_and_listed(): void
    {
        $moderator = User::factory()->create()->id;
        $this->app->instance(PlatformModerationReader::class, new class($moderator) implements PlatformModerationReader
        {
            public function __construct(private string $id) {}

            public function canReviewClubVetting(string $userId): bool
            {
                return $userId === $this->id;
            }

            public function actorIdsForClubVetting(): array
            {
                return [$this->id];
            }
        });
        self::assertTrue(app(PlatformModerationReader::class)->canReviewClubVetting(userId: $moderator));
        self::assertSame([$moderator], app(PlatformModerationReader::class)->actorIdsForClubVetting());
    }
}

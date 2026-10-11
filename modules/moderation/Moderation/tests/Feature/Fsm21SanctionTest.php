<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Contingent\Domain\Models\SchoolStaff;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Sanction;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class Fsm21SanctionTest extends TestCase
{
    use RefreshDatabase;

    private string $schoolA;

    private string $schoolB;

    private string $teacher;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $this->schoolA = School::factory()->create()->id;
        $this->schoolB = School::factory()->create()->id;
        $this->teacher = User::factory()->create()->id;
        $this->reviewer = User::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function (): void {
            SchoolStaff::factory()->create(['school_id' => $this->schoolA, 'user_id' => $this->teacher, 'is_active' => true]);
            SchoolStaff::factory()->create(['school_id' => $this->schoolA, 'user_id' => $this->reviewer, 'position' => 'admin', 'is_active' => true]);
        });
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolB), function (): void {
            SchoolStaff::factory()->create(['school_id' => $this->schoolB, 'user_id' => $this->teacher, 'is_active' => true]);
        });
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
            self::assertFalse(SchoolStaff::query()->where('school_id', $this->schoolA)->where('user_id', $this->teacher)->value('is_active'));
            self::assertSame('expired', app(SanctionProcess::class)->fire(edge: 'sanctions.expire', sanctionId: $sanctionId, payload: [], actorId: null));
            self::assertTrue(SchoolStaff::query()->where('school_id', $this->schoolA)->where('user_id', $this->teacher)->value('is_active'));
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
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), fn (): mixed => self::assertFalse(SchoolStaff::query()->where('user_id', $this->teacher)->value('is_active')));
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolB), fn (): mixed => self::assertTrue(SchoolStaff::query()->where('user_id', $this->teacher)->value('is_active')));
    }

    public function test_platform_ban_deactivates_all_schools(): void
    {
        $moderator = User::factory()->create()->id;
        $this->allowModerator($moderator);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function () use ($moderator): void {
            SchoolStaff::factory()->create(['school_id' => $this->schoolA, 'user_id' => $moderator, 'position' => 'admin', 'is_active' => true]);
            app(SchoolContextResolver::class)->runForSchool(userId: $moderator, schoolId: $this->schoolA, operation: function () use ($moderator): void {
                $reportId = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolA, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
                app(ComplaintProcess::class)->fire(edge: 'sanctions.take_in_review', reportId: $reportId, payload: [], actorId: $this->reviewer);
                app(ComplaintProcess::class)->fire(
                    edge: 'sanctions.resolve_with_sanction',
                    reportId: $reportId,
                    payload: ['user_id' => $this->teacher, 'kind' => SanctionKind::PlatformBan->value],
                    actorId: $moderator,
                );
            });
        });
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function (): void {
            self::assertFalse(SchoolStaff::query()->where('user_id', $this->teacher)->where('is_active', true)->exists());
        });
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolB), function (): void {
            self::assertFalse(SchoolStaff::query()->where('user_id', $this->teacher)->where('is_active', true)->exists());
        });
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            self::assertNull(Sanction::query()->where('user_id', $this->teacher)->value('school_id'));
        });
    }

    private function openAndReview(): string
    {
        $id = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolA, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
        app(ComplaintProcess::class)->fire(edge: 'sanctions.take_in_review', reportId: $id, payload: [], actorId: $this->reviewer);

        return $id;
    }

    private function inSchool(string $schoolId, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn () => app(SchoolContextResolver::class)->runForSchool(userId: $this->reviewer, schoolId: $schoolId, operation: $operation));
    }

    private function allowModerator(string $userId): void
    {
        $this->app->instance(PlatformModerationReader::class, new class($userId) implements PlatformModerationReader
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

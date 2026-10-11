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
use Moderation\Application\Processes\AppealProcess;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\AppealStatus;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Sanction;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class Fsm21AppealTest extends TestCase
{
    use RefreshDatabase;

    private string $school;

    private string $teacher;

    private string $issuer;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $this->school = School::factory()->create()->id;
        $this->teacher = User::factory()->create()->id;
        $this->issuer = User::factory()->create()->id;
        $this->reviewer = User::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->teacher, 'is_active' => false, 'fired_at' => now()]);
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->issuer, 'position' => 'admin', 'is_active' => true]);
        });
        $this->allowModerator($this->reviewer);
    }

    public function test_ac2_duplicate_appeal_is_rejected(): void
    {
        $sanctionId = $this->createSanction();
        $this->inSchool(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher));
        $this->inSchool(fn () => $this->rejected(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher)));
        self::assertSame(1, Appeal::query()->where('sanction_id', $sanctionId)->count());
    }

    public function test_ac3_issuer_cannot_review_own_sanction_appeal(): void
    {
        $sanctionId = $this->createSanction(issuedBy: $this->issuer);
        $appealId = $this->inSchool(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher));
        $this->inSchool(fn () => $this->rejected(fn () => app(AppealProcess::class)->fire(edge: 'sanctions.appeal_take_in_review', appealId: $appealId, payload: [], actorId: $this->issuer)));
        self::assertSame(AppealStatus::Submitted, Appeal::query()->findOrFail($appealId)->status);
    }

    public function test_overturn_atomically_revokes_sanction(): void
    {
        $sanctionId = $this->createSanction();
        $appealId = $this->inSchool(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher));
        $this->inSchool(function () use ($appealId, $sanctionId): void {
            app(AppealProcess::class)->fire(edge: 'sanctions.appeal_take_in_review', appealId: $appealId, payload: [], actorId: $this->reviewer);
            app(AppealProcess::class)->fire(edge: 'sanctions.appeal_overturn', appealId: $appealId, payload: [], actorId: $this->reviewer);
            self::assertSame(SanctionStatus::Revoked, Sanction::query()->findOrFail($sanctionId)->status);
            self::assertSame(AppealStatus::Overturned, Appeal::query()->findOrFail($appealId)->status);
        });
    }

    public function test_unique_sanction_id_ritual(): void
    {
        $sanctionId = $this->createSanction();
        $this->inSchool(fn () => Appeal::factory()->create(['sanction_id' => $sanctionId, 'submitted_by' => $this->teacher, 'status' => AppealStatus::Upheld]));
        $this->inSchool(fn () => $this->rejected(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher)));
    }

    private function createSanction(?string $issuedBy = null): string
    {
        return $this->inSchool(function () use ($issuedBy): string {
            $reportId = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->school, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->issuer);
            app(ComplaintProcess::class)->fire(edge: 'sanctions.take_in_review', reportId: $reportId, payload: [], actorId: $this->issuer);

            app(ComplaintProcess::class)->fire(
                edge: 'sanctions.resolve_with_sanction',
                reportId: $reportId,
                payload: ['user_id' => $this->teacher, 'kind' => SanctionKind::TeachingSuspension->value, 'issued_by' => $issuedBy ?? $this->issuer],
                actorId: $this->issuer,
            );

            return (string) Sanction::query()->where('report_id', $reportId)->value('id');
        });
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(SchoolContextResolver::class)->runForSchool(userId: $this->issuer, schoolId: $this->school, operation: $operation));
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

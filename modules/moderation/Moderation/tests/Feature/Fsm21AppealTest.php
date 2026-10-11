<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Moderation\Application\Processes\AppealProcess;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\AppealStatus;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/** C5.1: staff and moderator facts come from scripted School/Identity owners; settings from the policy snapshot. */
final class Fsm21AppealTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    private string $schoolId;

    private string $teacher;

    private string $issuer;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installCanonicalReferenceStub();
        $this->scriptOwners();
        $this->schoolId = $this->uuid();
        $this->teacher = $this->uuid();
        $this->issuer = $this->uuid();
        $this->reviewer = $this->uuid();
        $this->school->addStaff($this->schoolId, $this->teacher, active: false)->addReviewer($this->schoolId, $this->issuer);
        $this->school->platformModerators[] = $this->reviewer;
        $this->policy('school', $this->schoolId);
    }

    public function test_ac2_duplicate_appeal_is_rejected(): void
    {
        $sanctionId = $this->createSanction();
        $this->inSchool($this->schoolId, fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher));
        $this->inSchool($this->schoolId, fn () => $this->rejected(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher)));
        $this->inSchool($this->schoolId, fn () => self::assertSame(1, Appeal::query()->where('sanction_id', $sanctionId)->count()));
    }

    public function test_ac3_issuer_cannot_review_own_sanction_appeal(): void
    {
        $sanctionId = $this->createSanction(issuedBy: $this->issuer);
        $appealId = $this->inSchool($this->schoolId, fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher));
        $this->inSchool($this->schoolId, fn () => $this->rejected(fn () => app(AppealProcess::class)->fire(edge: 'sanctions.appeal_take_in_review', appealId: $appealId, payload: [], actorId: $this->issuer)));
        $this->inSchool($this->schoolId, fn () => self::assertSame(AppealStatus::Submitted, Appeal::query()->findOrFail($appealId)->status));
    }

    public function test_overturn_atomically_revokes_sanction(): void
    {
        $sanctionId = $this->createSanction();
        $appealId = $this->inSchool($this->schoolId, fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher));
        $this->inSchool($this->schoolId, function () use ($appealId, $sanctionId): void {
            app(AppealProcess::class)->fire(edge: 'sanctions.appeal_take_in_review', appealId: $appealId, payload: [], actorId: $this->reviewer);
            app(AppealProcess::class)->fire(edge: 'sanctions.appeal_overturn', appealId: $appealId, payload: [], actorId: $this->reviewer);
            self::assertSame(SanctionStatus::Revoked, Sanction::query()->findOrFail($sanctionId)->status);
            self::assertSame(AppealStatus::Overturned, Appeal::query()->findOrFail($appealId)->status);
        });
    }

    public function test_unique_sanction_id_ritual(): void
    {
        $sanctionId = $this->createSanction();
        $this->inSchool($this->schoolId, fn () => Appeal::factory()->create(['sanction_id' => $sanctionId, 'submitted_by' => $this->teacher, 'status' => AppealStatus::Upheld]));
        $this->inSchool($this->schoolId, fn () => $this->rejected(fn () => app(AppealProcess::class)->submit(payload: ['sanction_id' => $sanctionId], actorId: $this->teacher)));
    }

    private function createSanction(?string $issuedBy = null): string
    {
        return $this->inSchool($this->schoolId, function () use ($issuedBy): string {
            $reportId = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolId, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->issuer);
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

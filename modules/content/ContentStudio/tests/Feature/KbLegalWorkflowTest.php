<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Legal\ApproveSource;
use ContentStudio\Application\Knowledge\Legal\CatalogueLegalReport;
use ContentStudio\Application\Knowledge\Legal\RejectSource;
use ContentStudio\Application\Knowledge\Legal\ReopenSource;
use ContentStudio\Application\Knowledge\Legal\SubmitForLegalReview;
use ContentStudio\Domain\Knowledge\Enums\KbEditionKind;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actor = User::factory()->create();
    $this->tenant = app(TenantContext::class);
});

it('runs the legal review workflow through named edges', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'legal_status' => KbLegalStatus::Unreviewed->value,
            'created_by' => $this->actor->id,
        ]);

        app(SubmitForLegalReview::class)->execute(sourceId: $source->id, actorId: $this->actor->id);
        expect($source->fresh()->legal_status)->toBe(KbLegalStatus::LegalReviewPending);

        app(ApproveSource::class)->execute(
            sourceId: $source->id,
            actorId: $this->actor->id,
            payload: legalReviewPayload(publicDomainBasis: 'Author death + 70 years elapsed'),
        );

        $approved = $source->fresh();
        expect($approved->legal_status)->toBe(KbLegalStatus::Approved)
            ->and($approved->legal_reviewed_by)->toBe('External Counsel')
            ->and($approved->public_domain_basis)->toBe('Author death + 70 years elapsed');

        app(ReopenSource::class)->execute(sourceId: $source->id, actorId: $this->actor->id);
        expect($source->fresh()->legal_status)->toBe(KbLegalStatus::LegalReviewPending);

        app(RejectSource::class)->execute(
            sourceId: $source->id,
            actorId: $this->actor->id,
            payload: legalReviewPayload(notes: 'Rights chain incomplete'),
        );
        expect($source->fresh()->legal_status)->toBe(KbLegalStatus::Rejected);
    });
});

it('rejects approve without review metadata or rights basis for protected source types', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::ModernTextbook->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
            'created_by' => $this->actor->id,
        ]);

        expect(fn () => app(ApproveSource::class)->execute(
            sourceId: $source->id,
            actorId: $this->actor->id,
            payload: [
                'legal_reviewed_by' => '',
                'legal_reviewed_at' => now()->toIso8601String(),
                'legal_review_notes' => 'missing reviewer',
            ],
        ))->toThrow(LogicException::class, 'Policy отклонила переход.');

        expect(fn () => app(ApproveSource::class)->execute(
            sourceId: $source->id,
            actorId: $this->actor->id,
            payload: legalReviewPayload(),
        ))->toThrow(LogicException::class, 'Policy отклонила переход.');

        app(ApproveSource::class)->execute(
            sourceId: $source->id,
            actorId: $this->actor->id,
            payload: legalReviewPayload(licenseBasis: 'Publisher license 2024-01'),
        );

        expect($source->fresh()->legal_status)->toBe(KbLegalStatus::Approved)
            ->and($source->fresh()->license_basis)->toBe('Publisher license 2024-01');
    });
});

it('blocks direct legal_status updates outside the state machine', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $source = KbSource::factory()->create(['created_by' => $this->actor->id]);

        expect(fn () => $source->update(['legal_status' => KbLegalStatus::Approved->value]))
            ->toThrow(LogicException::class);

        expect(fn () => DB::table('kb_sources')->where('id', $source->id)->update(['legal_status' => KbLegalStatus::Approved->value]))
            ->toThrow(LogicException::class, 'Прямой UPDATE status вне именованного ребра запрещён.');
    });
});

it('keeps revised edition legal status independent from the original source', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $original = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'edition_kind' => KbEditionKind::Original->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
            'created_by' => $this->actor->id,
        ]);
        $revision = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'edition_kind' => KbEditionKind::RevisedEdition->value,
            'original_edition_source_id' => $original->id,
            'legal_status' => KbLegalStatus::Unreviewed->value,
            'created_by' => $this->actor->id,
        ]);

        app(ApproveSource::class)->execute(
            sourceId: $original->id,
            actorId: $this->actor->id,
            payload: legalReviewPayload(publicDomainBasis: 'PD basis for original edition'),
        );

        expect($original->fresh()->legal_status)->toBe(KbLegalStatus::Approved)
            ->and($revision->fresh()->legal_status)->toBe(KbLegalStatus::Unreviewed);
    });
});

it('audits each legal_status transition and reports catalogue counts by status', function (): void {
    $this->tenant->runFor(TenantKey::platform(), function (): void {
        $topic = KbTopic::factory()->create();
        $approvedSource = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
            'created_by' => $this->actor->id,
        ]);
        $pendingSource = KbSource::factory()->create([
            'source_type' => KbSourceType::Hybrid->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
            'created_by' => $this->actor->id,
        ]);

        app(ApproveSource::class)->execute(
            sourceId: $approvedSource->id,
            actorId: $this->actor->id,
            payload: legalReviewPayload(publicDomainBasis: 'PD basis'),
        );

        KbEntry::factory()->published(moderator: $this->actor)->create([
            'topic_id' => $topic->id,
            'source_id' => $approvedSource->id,
            'created_by' => $this->actor->id,
        ]);
        KbEntry::factory()->create([
            'topic_id' => $topic->id,
            'source_id' => $pendingSource->id,
            'status' => KbEntryStatus::Draft->value,
            'created_by' => $this->actor->id,
        ]);

        $report = app(CatalogueLegalReport::class)->byLegalStatus();
        $approvedRow = collect($report)->firstWhere('legal_status', KbLegalStatus::Approved->value);
        $pendingRow = collect($report)->firstWhere('legal_status', KbLegalStatus::LegalReviewPending->value);

        expect($approvedRow)->not->toBeNull()
            ->and($approvedRow['source_count'])->toBe(1)
            ->and($approvedRow['published_entry_count'])->toBe(1)
            ->and($pendingRow['source_count'])->toBe(1)
            ->and($pendingRow['published_entry_count'])->toBe(0)
            ->and(app(CatalogueLegalReport::class)->violatingPublishedEntryCount())->toBe(0);
    });
});

/** @return array{legal_reviewed_by: string, legal_reviewed_at: string, legal_review_notes: string, public_domain_basis?: string, license_basis?: string} */
function legalReviewPayload(?string $publicDomainBasis = null, ?string $licenseBasis = null, string $notes = 'Review complete'): array
{
    $payload = [
        'legal_reviewed_by' => 'External Counsel',
        'legal_reviewed_at' => now()->toIso8601String(),
        'legal_review_notes' => $notes,
    ];

    if ($publicDomainBasis !== null) {
        $payload['public_domain_basis'] = $publicDomainBasis;
    }

    if ($licenseBasis !== null) {
        $payload['license_basis'] = $licenseBasis;
    }

    return $payload;
}

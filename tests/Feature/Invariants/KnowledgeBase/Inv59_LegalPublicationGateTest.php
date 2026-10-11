<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Legal\ApproveSource;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Detectors\PublishedWithoutLegalApprovalDetector;
use Contingent\Contracts\PrescreenPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('KnowledgeBaseInvariants');

beforeEach(function (): void {
    $this->mock(PrescreenPort::class, function ($mock): void {
        $mock->shouldReceive('start')->andReturn(['verdict' => 'allow']);
    });
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('KnowledgeBaseInvariants inv 59', function (): void {
    it('publishes protected sources only after legal approval', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $moderator = User::factory()->create();

        $tenant->runFor(TenantKey::platform(), function () use ($actor, $moderator): void {
            $source = KbSource::factory()->create([
                'source_type' => KbSourceType::ModernTextbook->value,
                'legal_status' => KbLegalStatus::LegalReviewPending->value,
                'created_by' => $actor->id,
            ]);
            app(ApproveSource::class)->execute(
                sourceId: $source->id,
                actorId: $actor->id,
                payload: kbInvariantLegalPayload(publicDomainBasis: 'PD-59'),
            );
            $entry = kbInvariantDraftEntry(creator: $actor, sourceId: $source->id);
            kbInvariantPublish(entry: $entry, actor: $actor, moderator: $moderator);
            expect($entry->fresh()->status->value)->toBe('published');
        });

        expect(kbRunDetector(fn () => app(PublishedWithoutLegalApprovalDetector::class)->entryIds()))->toBe([]);
    });

    it('detector lists published rows with protected sources lacking legal approval', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $moderator = User::factory()->create();
        $entryId = $tenant->runFor(TenantKey::platform(), function () use ($actor, $moderator): string {
            $source = KbSource::factory()->create([
                'source_type' => KbSourceType::SovietTextbook->value,
                'legal_status' => KbLegalStatus::Rejected->value,
                'created_by' => $actor->id,
            ]);
            $entry = KbEntry::factory()->published(moderator: $moderator)->create([
                'source_id' => $source->id,
                'created_by' => $actor->id,
            ]);

            return $entry->id;
        });

        expect(kbRunDetector(fn () => app(PublishedWithoutLegalApprovalDetector::class)->entryIds()))->toBe([$entryId]);
    });

    it('negative ritual: publication service blocks unapproved protected sources', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $moderator = User::factory()->create();

        $tenant->runFor(TenantKey::platform(), function () use ($actor, $moderator): void {
            $source = KbSource::factory()->create([
                'source_type' => KbSourceType::Hybrid->value,
                'legal_status' => KbLegalStatus::LegalReviewPending->value,
                'created_by' => $actor->id,
            ]);
            $entry = kbInvariantDraftEntry(creator: $actor, sourceId: $source->id);
            kbInvariantSubmit(entry: $entry, actor: $actor);

            expect(fn () => kbInvariantPublish(entry: $entry, actor: $actor, moderator: $moderator))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        });
    });
});

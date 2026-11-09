<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Detectors\PublishedWithoutLegalApprovalDetector;
use Contingent\Contracts\PrescreenPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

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

describe('KnowledgeBaseInvariants inv 62', function (): void {
    it('rejects class-scoped override publication when legal gate fails', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $moderator = User::factory()->create();
        $classScopeId = (string) Str::uuid7();

        $tenant->runFor(TenantKey::platform(), function () use ($actor, $moderator, $classScopeId): void {
            $source = KbSource::factory()->create([
                'source_type' => KbSourceType::ModernTextbook->value,
                'legal_status' => KbLegalStatus::LegalReviewPending->value,
                'created_by' => $actor->id,
            ]);
            $entry = kbInvariantDraftEntry(creator: $actor, overrides: [
                'source_id' => $source->id,
                'scope_type' => 'org_classes',
                'scope_id' => $classScopeId,
                'mode' => KbEntryMode::Override->value,
            ], sourceId: $source->id);
            kbInvariantSubmit(entry: $entry, actor: $actor);

            expect(fn () => kbInvariantPublish(entry: $entry, actor: $actor, moderator: $moderator))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        });
    });

    it('detector stays clean when override rows respect publication gates', function (): void {
        expect(kbRunDetector(fn () => app(PublishedWithoutLegalApprovalDetector::class)->entryIds()))->toBe([]);
    });

    it('negative ritual: override rows cannot bypass moderation metadata check', function (): void {
        $tenant = app(TenantContext::class);
        $actor = User::factory()->create();
        $classScopeId = (string) Str::uuid7();

        $tenant->runFor(TenantKey::platform(), function () use ($actor, $classScopeId): void {
            $entry = kbInvariantDraftEntry(creator: $actor, overrides: [
                'scope_type' => 'org_classes',
                'scope_id' => $classScopeId,
                'mode' => KbEntryMode::Override->value,
            ]);
            kbInvariantSubmit(entry: $entry, actor: $actor);

            expect(fn () => app(PublishEntry::class)->execute(
                entryId: $entry->id,
                actorId: $actor->id,
                payload: [],
            ))->toThrow(LogicException::class);
        });
    });
});

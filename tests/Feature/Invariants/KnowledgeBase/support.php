<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;

function kbRunDetector(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $operation);
}

/** @param array<string, mixed> $overrides */
function kbInvariantDraftEntry(User $creator, array $overrides = [], ?string $sourceId = null): KbEntry
{
    return KbEntry::factory()->create([
        'source_id' => $sourceId,
        'status' => KbEntryStatus::Draft->value,
        'created_by' => $creator->id,
        ...$overrides,
    ]);
}

function kbInvariantSubmit(KbEntry $entry, User $actor): void
{
    app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $actor->id);
    $entry->refresh();
}

function kbInvariantPublish(KbEntry $entry, User $actor, User $moderator): KbEntry
{
    if ($entry->status === KbEntryStatus::Draft) {
        kbInvariantSubmit(entry: $entry, actor: $actor);
    }

    app(PublishEntry::class)->execute(
        entryId: $entry->id,
        actorId: $moderator->id,
        payload: [
            'moderated_by' => $moderator->id,
            'moderated_at' => now('UTC')->toIso8601String(),
        ],
    );

    return $entry->fresh();
}

/** @return array{legal_reviewed_by: string, legal_reviewed_at: string, legal_review_notes: string, public_domain_basis?: string} */
function kbInvariantLegalPayload(?string $publicDomainBasis = null): array
{
    $payload = [
        'legal_reviewed_by' => 'External Counsel',
        'legal_reviewed_at' => now()->toIso8601String(),
        'legal_review_notes' => 'Review complete',
    ];
    if ($publicDomainBasis !== null) {
        $payload['public_domain_basis'] = $publicDomainBasis;
    }

    return $payload;
}

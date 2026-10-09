<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Models\KbEntry;

final readonly class PublicationGuards
{
    public function __construct(private LegalPublicationGate|false|null $legalGate = null) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canPublish(array $snapshot, array $payload): bool
    {
        /** @var KbEntry|null $entry */
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.publication.publicationguards.canPublish');
        $entry = KbEntry::query()->with('source')->find($snapshot['id']);
        if ($entry === null) {
            return false;
        }

        $entryId = $entry->getKey();
        if (! is_string($entryId) || ! \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->legalGate, \ContentStudio\Contracts\LegalPublicationGate::class)->isCleared(kbEntryId: $entryId)->cleared) {
            return false;
        }

        $moderatedBy = $payload['moderated_by'] ?? $snapshot['moderated_by'] ?? null;
        $moderatedAt = $payload['moderated_at'] ?? $snapshot['moderated_at'] ?? null;

        return is_string($moderatedBy) && $moderatedBy !== '' && $moderatedAt !== null && $moderatedAt !== '';
    }
}

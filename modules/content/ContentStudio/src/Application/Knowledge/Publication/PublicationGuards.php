<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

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
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.publication.publicationguards.canPublish', 'content');
        $entry = KbEntry::query()->with('source')->find($snapshot['id']);
        if ($entry === null) {
            return false;
        }

        if (app(KbPublishContext::class)->prescreen?->verdict !== 'allow'
            || ! app(KbPublicationBinding::class)->matches($snapshot, app(KbPublishContext::class)->prescreen)) {
            return false;
        }
        if ($entry->source_id !== null) {
            KbSource::query()->lockForUpdate()->findOrFail($entry->source_id);
        }

        $entryId = $entry->getKey();
        if (! is_string($entryId) || ! RuntimeOwnerAdmission::resolveCollaborator($this->legalGate, LegalPublicationGate::class)->isCleared(kbEntryId: $entryId)->cleared) {
            return false;
        }

        $moderatedBy = $payload['moderated_by'] ?? $snapshot['moderated_by'] ?? null;
        $moderatedAt = $payload['moderated_at'] ?? $snapshot['moderated_at'] ?? null;

        return is_string($moderatedBy) && $moderatedBy !== '' && $moderatedAt !== null && $moderatedAt !== '';
    }
}

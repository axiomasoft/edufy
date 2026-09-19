<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Moderation\KbPrescreenAdapter;

final readonly class KbEntryPublicationActions
{
    public function __construct(
        private KbPrescreenAdapter $prescreen,
        private KbSubmitPrescreenContext $submitContext,
        private KbPublishContext $publishContext,
        private KbCacheInvalidator $cacheInvalidator,
        private ArchiveEntry $archiveEntry,
    ) {}

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function runSubmitPrescreen(array $snapshot, array $payload): bool
    {
        $this->submitContext->remember(
            outcome: $this->prescreen->screen(entryId: (string) $snapshot['id'], snapshot: $snapshot),
        );

        return true;
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function submitTarget(array $snapshot, array $payload): string
    {
        return $this->submitContext->outcome?->targetStatus ?? KbEntryStatus::PendingModeration->value;
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function submitAction(array $snapshot, array $payload): null
    {
        return null;
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function preparePublish(array $snapshot, array $payload): null
    {
        $scopeQuery = KbEntry::query()
            ->where('topic_id', $snapshot['topic_id'])
            ->where('scope_type', $snapshot['scope_type'])
            ->where('scope_id', $snapshot['scope_id'])
            ->where('age_min', $snapshot['age_min'])
            ->where('age_max', $snapshot['age_max']);

        $previous = (clone $scopeQuery)
            ->where('status', KbEntryStatus::Published->value)
            ->where('id', '!=', $snapshot['id'])
            ->lockForUpdate()
            ->first();

        if ($previous !== null) {
            $this->archiveEntry->execute(
                entryId: $previous->id,
                actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            );
        }

        $maxVersion = (int) ((clone $scopeQuery)->max('version') ?? 0);

        if ($previous !== null) {
            $this->publishContext->version = $maxVersion + 1;
        } else {
            $this->publishContext->version = max((int) ($snapshot['version'] ?? 1), 1);
        }
        $this->cacheInvalidator->touchTopicInTransaction(topicId: (string) $snapshot['topic_id']);

        return null;
    }

    /** @param array<string, mixed> $snapshot @param array<string, mixed> $payload */
    public function archiveAction(array $snapshot, array $payload): null
    {
        if (($snapshot['status'] ?? null) === KbEntryStatus::Published->value) {
            $this->cacheInvalidator->touchTopicInTransaction(topicId: (string) $snapshot['topic_id']);
        }

        return null;
    }
}

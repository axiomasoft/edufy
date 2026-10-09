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
        private KbPrescreenAdapter|false|null $prescreen = null,
        private KbSubmitPrescreenContext|false|null $submitContext = null,
        private KbPublishContext|false|null $publishContext = null,
        private KbCacheInvalidator|false|null $cacheInvalidator = null,
        private ArchiveEntry|false|null $archiveEntry = null,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function runSubmitPrescreen(array $snapshot, array $payload): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->submitContext, \ContentStudio\Application\Knowledge\Publication\KbSubmitPrescreenContext::class)->remember(
            outcome: \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->prescreen, \ContentStudio\Infrastructure\Moderation\KbPrescreenAdapter::class)->screen(entryId: $this->requiredString($snapshot, 'id'), snapshot: $snapshot),
        );

        return true;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function submitTarget(array $snapshot, array $payload): string
    {
        $outcome = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->submitContext, \ContentStudio\Application\Knowledge\Publication\KbSubmitPrescreenContext::class)->outcome;

        return $outcome === null ? KbEntryStatus::PendingModeration->value : $outcome->targetStatus;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function submitAction(array $snapshot, array $payload): null
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function preparePublish(array $snapshot, array $payload): null
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.publication.kbentrypublicationactions.preparePublish');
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
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->archiveEntry, \ContentStudio\Application\Knowledge\Publication\ArchiveEntry::class)->execute(
                entryId: $previous->id,
                actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            );
        }

        $maxVersion = $this->integerValue((clone $scopeQuery)->max('version'), 0);

        if ($previous !== null) {
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->publishContext, \ContentStudio\Application\Knowledge\Publication\KbPublishContext::class)->version = $maxVersion + 1;
        } else {
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->publishContext, \ContentStudio\Application\Knowledge\Publication\KbPublishContext::class)->version = max($this->integerValue($snapshot['version'] ?? null, 1), 1);
        }
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->cacheInvalidator, \ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator::class)->touchTopicInTransaction(topicId: $this->requiredString($snapshot, 'topic_id'));

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function archiveAction(array $snapshot, array $payload): null
    {
        if (($snapshot['status'] ?? null) === KbEntryStatus::Published->value) {
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->cacheInvalidator, \ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator::class)->touchTopicInTransaction(topicId: $this->requiredString($snapshot, 'topic_id'));
        }

        return null;
    }

    /** @param array<string, mixed> $values */
    private function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Expected a non-empty string for {$key}.");
        }

        return $value;
    }

    private function integerValue(mixed $value, int $default): int
    {
        if ($value === null) {
            return $default;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new \LogicException('Expected an integer value.');
    }
}

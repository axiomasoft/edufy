<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class KbEntryPublicationActions
{
    public function __construct(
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
        $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->submitContext, KbSubmitPrescreenContext::class)->outcome;

        return app(KbPublicationBinding::class)->matches($snapshot, $outcome);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function submitTarget(array $snapshot, array $payload): string
    {
        $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->submitContext, KbSubmitPrescreenContext::class)->outcome;

        return $outcome === null ? KbEntryStatus::PendingModeration->value : $outcome->targetStatus;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function submitAction(array $snapshot, array $payload): null
    {
        $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->submitContext, KbSubmitPrescreenContext::class)->outcome;
        if ($outcome?->verdict === 'allow') {
            app(KbPublicationBinding::class)->accept($outcome);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function preparePublish(array $snapshot, array $payload): null
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.publication.kbentrypublicationactions.preparePublish', 'content');
        $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->prescreen;
        if ($outcome === null) {
            throw new \LogicException('KB publication requires a current prescreen.');
        }
        RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->basisId = app(KbPublicationBinding::class)->accept($outcome);
        // Serialize the shared display-version lane without remote/cache IO.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['kb.publish:'.$snapshot['topic_id']]);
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
            RuntimeOwnerAdmission::resolveCollaborator($this->archiveEntry, ArchiveEntry::class)->execute(
                entryId: $previous->id,
                actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null,
            );
        }

        $maxVersion = $this->integerValue((clone $scopeQuery)->max('version'), 0);

        if ($previous !== null) {
            RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->version = $maxVersion + 1;
        } else {
            RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->version = max($this->integerValue($snapshot['version'] ?? null, 1), 1);
        }
        app(AuditPort::class)->write(new AuditRecord(
            action: 'kb_entry.publication_bound', actorId: $payload['_actor_id'], schoolId: $outcome->basis->school_id,
            objectType: 'kb_entry', objectId: $snapshot['id'], payload: [
                'basis_id' => $outcome->basis->id, 'object_revision' => $outcome->basis->object_revision,
                'content_hash' => $outcome->basis->request['content_hash'], 'verdict_id' => $outcome->result['prescreen_id'],
                'policy_version' => $outcome->result['policy_version'],
                'display_version' => RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->version,
            ],
        ));
        RuntimeOwnerAdmission::resolveCollaborator($this->cacheInvalidator, KbCacheInvalidator::class)->touchTopic(topicId: $this->requiredString($snapshot, 'topic_id'));

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function archiveAction(array $snapshot, array $payload): null
    {
        if (($snapshot['status'] ?? null) === KbEntryStatus::Published->value) {
            RuntimeOwnerAdmission::resolveCollaborator($this->cacheInvalidator, KbCacheInvalidator::class)->touchTopic(topicId: $this->requiredString($snapshot, 'topic_id'));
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

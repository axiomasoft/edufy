<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Content;

use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Fresh query with explicit actor context; no positive cache, fallback or automatic retry. */
final readonly class HttpMaterialPassageReader implements MaterialPassageReader
{
    public const OPERATION = 'content.passages.read';

    public function __construct(private WireClient $client, private TenantContext $tenant, private CallContext $context) {}

    public function read(string $learnerId, string $classId, string $topicId, string $entryId,
        int $sectionIndex, int $requestedRevision): MaterialPassageRead
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school' || $scope->id === null || $this->context->actorCredential === null
            || $this->context->actorCredential === '' || $this->context->scope['type'] !== 'school'
            || $this->context->scope['owner'] !== 'content' || $this->context->scope['id'] !== $scope->id
            || $this->context->scope['purpose'] !== 'passages.read') {
            throw $this->unavailable('actor_context_required');
        }
        $reply = $this->client->call(self::OPERATION, [
            'actor_id' => $learnerId, 'learner_id' => $learnerId, 'class_id' => $classId,
            'topic_id' => $topicId, 'entry_id' => $entryId, 'section_index' => $sectionIndex,
            'requested_revision' => $requestedRevision, 'purpose' => 'lesson.read',
        ], $this->context);
        $result = is_array($reply->data) ? ($reply->data['result'] ?? null) : null;
        if (! $reply->ok() || $reply->pending() || ! is_array($result)) {
            throw $this->unavailable('wire:'.($reply->error?->value ?? 'contract_violation').':'.$reply->outcome->value);
        }
        $this->tenant->assertKey($scope);
        $status = MaterialPassageStatus::tryFrom($result['status'] ?? '');
        if ($status === null || ! array_key_exists('passage', $result)) {
            throw $this->unavailable('wire:contract_violation:not_applied');
        }
        $passage = $result['passage'];
        if ($status === MaterialPassageStatus::Available) {
            $rights = is_array($passage) ? ($passage['rights'] ?? null) : null;
            $text = is_array($passage) ? ($passage['text'] ?? null) : null;
            if (! is_array($passage) || ! is_array($rights) || ! is_string($text) || trim($text) === ''
                || strlen($text) > 4096 || ! mb_check_encoding($text, 'UTF-8')
                || ($passage['entry_id'] ?? null) !== $entryId || ($passage['topic_id'] ?? null) !== $topicId
                || ($passage['section_index'] ?? null) !== $sectionIndex
                || ($passage['material_revision'] ?? null) !== $requestedRevision
                || ($passage['section_hash'] ?? null) !== 'sha-256:'.hash('sha256', $text)
                || ($rights['decision'] ?? null) !== 'allowed' || ($rights['actor_id'] ?? null) !== $learnerId
                || ($rights['school_id'] ?? null) !== $scope->id || ($rights['class_id'] ?? null) !== $classId
                || ($rights['purpose'] ?? null) !== 'lesson.read') {
                throw $this->unavailable('wire:contract_violation:not_applied');
            }
        } elseif ($passage !== null) {
            throw $this->unavailable('wire:contract_violation:not_applied');
        }

        return new MaterialPassageRead($status, $passage);
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.content.material_passage.read', 'content', $reason);
    }
}

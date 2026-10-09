<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Infrastructure\Persistence\KnowledgeMapStoreRepository;

final readonly class UpdateKnowledgeMap implements KnowledgeProfile
{
    public function __construct(
        private ConsentRevocationHandler|false|null $consentGate = null,
        private KnowledgeMapStoreRepository|false|null $store = null,
        private TopicResolutionPort|false|null $topics = null,
    ) {}

    public function applyRunResult(string $studentId, string $disciplineId, KnowledgeRunDelta $delta): KnowledgeMapEntryData
    {
        OwnerAdmission::resolve($this->consentGate, ConsentRevocationHandler::class)->assertProfileUpdatesAllowed(studentId: $studentId);

        $kbTopicId = null;
        if ($delta->catalogTopicKey !== null) {
            $kbTopicId = OwnerAdmission::resolve($this->topics, TopicResolutionPort::class)->resolveByKey(topicKey: $delta->catalogTopicKey)?->id;
        }

        return OwnerAdmission::resolve($this->store, KnowledgeMapStoreRepository::class)->upsert(
            studentId: $studentId,
            disciplineId: $disciplineId,
            delta: $delta,
            kbTopicId: $kbTopicId,
        )->toData();
    }
}

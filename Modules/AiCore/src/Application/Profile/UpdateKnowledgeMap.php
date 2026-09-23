<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Contracts\TopicResolutionPort;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Infrastructure\Persistence\KnowledgeMapStoreRepository;

final readonly class UpdateKnowledgeMap implements KnowledgeProfile
{
    public function __construct(
        private ConsentRevocationHandler $consentGate,
        private KnowledgeMapStoreRepository $store,
        private TopicResolutionPort $topics,
    ) {}

    public function applyRunResult(string $studentId, string $disciplineId, KnowledgeRunDelta $delta): KnowledgeMapEntryData
    {
        $this->consentGate->assertProfileUpdatesAllowed(studentId: $studentId);

        $kbTopicId = null;
        if ($delta->catalogTopicKey !== null) {
            $kbTopicId = $this->topics->resolveByKey(topicKey: $delta->catalogTopicKey)?->id;
        }

        return $this->store->upsert(
            studentId: $studentId,
            disciplineId: $disciplineId,
            delta: $delta,
            kbTopicId: $kbTopicId,
        )->toData();
    }
}

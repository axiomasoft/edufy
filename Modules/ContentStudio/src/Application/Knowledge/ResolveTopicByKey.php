<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use AiCore\Contracts\TopicRef;
use ContentStudio\Domain\Knowledge\Models\KbTopic;

final readonly class ResolveTopicByKey
{
    public function execute(string $topicKey): ?TopicRef
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.resolvetopicbykey.execute');
        /** @var KbTopic|null $topic */
        $topic = KbTopic::query()
            ->where('topic_key', $topicKey)
            ->where('is_active', true)
            ->first();

        if ($topic === null) {
            return null;
        }

        return new TopicRef(id: $topic->id, topicKey: $topic->topic_key);
    }

    public function byId(string $topicId): ?TopicRef
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.resolvetopicbykey.byId');
        /** @var KbTopic|null $topic */
        $topic = KbTopic::query()
            ->whereKey($topicId)
            ->where('is_active', true)
            ->first();

        return $topic === null ? null : new TopicRef(id: $topic->id, topicKey: $topic->topic_key);
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Application\Ports\Ai\TopicRef;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ResolveTopicByKey
{
    public function execute(string $topicKey): ?TopicRef
    {
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.resolvetopicbykey.execute', 'content');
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
        RuntimeOwnerAdmission::requireFor('content.application.knowledge.resolvetopicbykey.byId', 'content');
        /** @var KbTopic|null $topic */
        $topic = KbTopic::query()
            ->whereKey($topicId)
            ->where('is_active', true)
            ->first();

        return $topic === null ? null : new TopicRef(id: $topic->id, topicKey: $topic->topic_key);
    }
}

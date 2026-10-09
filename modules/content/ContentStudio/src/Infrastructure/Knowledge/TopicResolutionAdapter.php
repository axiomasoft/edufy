<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use ContentStudio\Application\Knowledge\ResolveTopicByKey;
use ContentStudio\Application\Ports\Ai\TopicRef;
use ContentStudio\Application\Ports\Ai\TopicResolutionPort;

final readonly class TopicResolutionAdapter implements TopicResolutionPort
{
    public function __construct(private ResolveTopicByKey $resolver) {}

    public function resolveByKey(string $topicKey): ?TopicRef
    {
        return $this->resolver->execute(topicKey: $topicKey);
    }

    public function resolveById(string $topicId): ?TopicRef
    {
        return $this->resolver->byId(topicId: $topicId);
    }
}

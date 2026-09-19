<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use AiCore\Contracts\TopicRef;
use AiCore\Contracts\TopicResolutionPort;
use ContentStudio\Application\Knowledge\ResolveTopicByKey;

final readonly class TopicResolutionAdapter implements TopicResolutionPort
{
    public function __construct(private ResolveTopicByKey $resolver) {}

    public function resolveByKey(string $topicKey): ?TopicRef
    {
        return $this->resolver->execute(topicKey: $topicKey);
    }
}

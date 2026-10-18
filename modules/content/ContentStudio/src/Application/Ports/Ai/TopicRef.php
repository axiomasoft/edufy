<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/TopicRef (owner: ai); requires the owning protocol configuration. */
final readonly class TopicRef
{
    public function __construct(
        public string $id,
        public string $topicKey,
    ) {}
}

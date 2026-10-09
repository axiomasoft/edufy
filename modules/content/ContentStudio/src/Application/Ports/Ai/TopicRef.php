<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/TopicRef (owner: ai); disposition pending:C4.2 (A2.5). */
final readonly class TopicRef
{
    public function __construct(
        public string $id,
        public string $topicKey,
    ) {}
}

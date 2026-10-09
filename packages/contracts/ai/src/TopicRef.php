<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class TopicRef
{
    public function __construct(
        public string $id,
        public string $topicKey,
    ) {}
}

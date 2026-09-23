<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface TopicResolutionPort
{
    public function resolveByKey(string $topicKey): ?TopicRef;

    public function resolveById(string $topicId): ?TopicRef;
}

<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/TopicResolutionPort (owner: ai); requires the owning protocol configuration. */
interface TopicResolutionPort
{
    public function resolveByKey(string $topicKey): ?TopicRef;

    public function resolveById(string $topicId): ?TopicRef;
}

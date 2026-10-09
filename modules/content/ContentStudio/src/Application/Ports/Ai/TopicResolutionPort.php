<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/TopicResolutionPort (owner: ai); disposition pending:C4.2 (A2.5). */
interface TopicResolutionPort
{
    public function resolveByKey(string $topicKey): ?TopicRef;

    public function resolveById(string $topicId): ?TopicRef;
}

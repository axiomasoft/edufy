<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Knowledge;

interface KbCacheInvalidatorPort
{
    public function touchTopicInTransaction(string $topicId): void;
}

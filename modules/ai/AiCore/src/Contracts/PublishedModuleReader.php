<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface PublishedModuleReader
{
    public function isPublished(string $moduleId): bool;
}

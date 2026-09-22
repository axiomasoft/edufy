<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

interface PublishedModuleReader
{
    public function isPublished(string $moduleId): bool;
}

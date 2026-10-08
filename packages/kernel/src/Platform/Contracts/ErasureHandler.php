<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ?ErasureReport;
}

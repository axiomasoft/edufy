<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

interface ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ?ErasureReport;
}

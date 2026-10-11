<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Edufy\Kernel\Lifecycle\ErasureReport;

interface AuditRetention
{
    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport;
}

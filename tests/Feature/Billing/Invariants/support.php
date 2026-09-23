<?php

declare(strict_types=1);

use Platform\Contracts\TenantContext;

require_once __DIR__.'/../Ledger/support.php';

function billingRunDetector(callable $operation): mixed
{
    return app(TenantContext::class)->runPlatform(operation: $operation);
}

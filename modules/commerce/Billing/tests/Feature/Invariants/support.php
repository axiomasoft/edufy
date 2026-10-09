<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;

require_once __DIR__.'/../Ledger/support.php';

function billingRunDetector(callable $operation): mixed
{
    return app(TenantContext::class)->runPlatform(operation: $operation);
}

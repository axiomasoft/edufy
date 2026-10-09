<?php

declare(strict_types=1);
use Edufy\Kernel\Tenancy\TenantContext;

function communicationsRunDetector(callable $operation): mixed
{
    return app(TenantContext::class)->runPlatform(operation: $operation);
}
function communicationsRunForSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $operation);
}

function communicationsRunPlatform(callable $operation): mixed
{
    return app(TenantContext::class)->runPlatform(operation: $operation);
}

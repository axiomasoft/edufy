<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

function socialUseFakeDriver(): void
{
    config(['social.driver' => 'fake']);
}

function socialRunForSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
}

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

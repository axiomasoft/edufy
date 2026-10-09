<?php

declare(strict_types=1);

use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Edufy\Kernel\Tenancy\TenantContext;

function socialUseFakeDriver(): void
{
    config(['social.driver' => 'fake']);
}

function socialRunForSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $operation);
}

function socialGrantConsent(string $actorId, string $studentId, string $type, string $schoolId): void
{
    app(ConsentService::class)->grant(new ConsentRequest(
        actorId: $actorId,
        studentId: $studentId,
        type: $type,
        scope: ConsentScope::School,
        schoolId: $schoolId,
        policyVersion: 'v1',
    ));
}

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

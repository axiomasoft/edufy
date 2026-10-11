<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Social\Application\Ports\Identity\ConsentRequest;
use Social\Application\Ports\Identity\ConsentScope;
use Social\Application\Ports\Identity\ConsentService;

function socialUseFakeDriver(): void
{
    config(['social.driver' => 'fake']);
}

function socialRunForSchool(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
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

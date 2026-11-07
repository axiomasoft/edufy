<?php

declare(strict_types=1);

use AiCore\Application\Routing\RouteMultiDeploymentInvocation;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('records per-invocation fallback usage and settlement action under tenant scope on guarded PG16', function (): void {
    $school = aiLifecycleSchool();
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(MultiDeploymentRoutingPort::class, $witness);

    aiInSchool($school->id, function () use ($school): void {
        $service = app(RouteMultiDeploymentInvocation::class);

        $receipt = $service->recordUsage(
            schoolId: $school->id,
            sessionId: 'sess-fallback-pg16',
            invocationId: 'inv-fallback-pg16',
            primaryDeploymentId: 'dep-ru-1',
            selectedDeploymentId: 'dep-ru-2',
            fallbackReason: 'primary_rate_limited',
            promptTokens: 200,
            cachedPromptTokens: 50,
            completionTokens: 80,
            costMinorUnits: 45,
            certainty: 'actual',
        );

        expect($receipt->fallbackOccurred)->toBeTrue()
            ->and($receipt->settlementAction)->toBe('capture')
            ->and($receipt->costMinorUnits)->toBe(45);
    });
});

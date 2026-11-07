<?php

declare(strict_types=1);

use AiCore\Application\Routing\RouteMultiDeploymentInvocation;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('enforces no-transaction guard and host data-residency policies during multi-deployment routing on guarded PG16', function (): void {
    $school = aiLifecycleSchool();
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(MultiDeploymentRoutingPort::class, $witness);

    aiInSchool($school->id, function () use ($school): void {
        $service = app(RouteMultiDeploymentInvocation::class);

        DB::transaction(function () use ($service, $school): void {
            expect(fn () => $service->route(
                schoolId: $school->id,
                sessionId: 'sess-route-pg16',
                invocationId: 'inv-route-pg16',
                taskType: 'tutor_turn',
                residencyPolicy: 'ru_local_only',
                cacheKey: 'cache-pg16',
                candidateDeployments: [
                    ['deployment_id' => 'dep-ru-1', 'provider' => 'prov-a', 'region' => 'ru-central1', 'healthy' => true, 'residency_approved' => true],
                ],
            ))->toThrow(DomainException::class, 'MULTI_DEPLOYMENT_ROUTING_REQUIRES_NO_TRANSACTION');
        });

        $decision = $service->route(
            schoolId: $school->id,
            sessionId: 'sess-route-pg16',
            invocationId: 'inv-route-pg16',
            taskType: 'tutor_turn',
            residencyPolicy: 'ru_local_only',
            cacheKey: 'cache-pg16',
            candidateDeployments: [
                ['deployment_id' => 'dep-us-east', 'provider' => 'prov-us', 'region' => 'us-east1', 'healthy' => true, 'residency_approved' => true],
                ['deployment_id' => 'dep-ru-1', 'provider' => 'prov-a', 'region' => 'ru-central1', 'healthy' => false, 'residency_approved' => true],
                ['deployment_id' => 'dep-ru-2', 'provider' => 'prov-b', 'region' => 'ru-central1', 'healthy' => true, 'residency_approved' => true],
            ],
        );

        expect($decision->selectedDeploymentId)->toBe('dep-ru-2')
            ->and($decision->residencyCompliant)->toBeTrue()
            ->and($decision->usedFallback)->toBeTrue()
            ->and($decision->cacheStatus)->toBe('bypassed_on_fallback');
    });
});

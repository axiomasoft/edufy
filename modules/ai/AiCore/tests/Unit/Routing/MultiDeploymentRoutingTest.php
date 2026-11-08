<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableMultiDeploymentRouting;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('routes across multiple deployments under host data-residency policies and bypasses incompatible cache on fallback', function (): void {
    $unavailable = new UnavailableMultiDeploymentRouting;

    expect(fn () => $unavailable->routeInvocation(
        schoolId: 'school-route-1',
        sessionId: 'sess-r1',
        invocationId: 'inv-r1',
        taskType: 'tutor_turn',
        residencyPolicy: 'ru_local_only',
        cacheKey: 'cache-k1',
        candidateDeployments: [
            ['deployment_id' => 'dep-1', 'provider' => 'prov-a', 'region' => 'ru-central1', 'healthy' => true, 'residency_approved' => true],
        ],
    ))->toThrow(CapabilityUnavailable::class, 'multiple_provider_credentials_and_data_policies_not_configured');

    $witness = new SyntheticP09TextJourneyWitnesses;
    $witness->seedWarmCache('dep-ru-primary', 'cache-k1', 'prov-a');

    $primaryHit = $witness->routeInvocation(
        schoolId: 'school-route-1',
        sessionId: 'sess-r1',
        invocationId: 'inv-r1',
        taskType: 'tutor_turn',
        residencyPolicy: 'ru_local_only',
        cacheKey: 'cache-k1',
        candidateDeployments: [
            ['deployment_id' => 'dep-ru-primary', 'provider' => 'prov-a', 'region' => 'ru-central1', 'healthy' => true, 'residency_approved' => true],
            ['deployment_id' => 'dep-ru-backup', 'provider' => 'prov-b', 'region' => 'ru-central1', 'healthy' => true, 'residency_approved' => true],
        ],
    );

    expect($primaryHit->selectedDeploymentId)->toBe('dep-ru-primary')
        ->and($primaryHit->cacheStatus)->toBe('hit')
        ->and($primaryHit->usedFallback)->toBeFalse();

    // Foreign region candidate is rejected under ru_local_only; unhealthy primary falls back to compliant backup with bypassed cache
    $fallback = $witness->routeInvocation(
        schoolId: 'school-route-1',
        sessionId: 'sess-r1',
        invocationId: 'inv-r2',
        taskType: 'tutor_turn',
        residencyPolicy: 'ru_local_only',
        cacheKey: 'cache-k1',
        candidateDeployments: [
            ['deployment_id' => 'dep-eu-foreign', 'provider' => 'prov-eu', 'region' => 'eu-west1', 'healthy' => true, 'residency_approved' => true],
            ['deployment_id' => 'dep-ru-primary', 'provider' => 'prov-a', 'region' => 'ru-central1', 'healthy' => false, 'residency_approved' => true],
            ['deployment_id' => 'dep-ru-backup', 'provider' => 'prov-b', 'region' => 'ru-central1', 'healthy' => true, 'residency_approved' => true],
        ],
    );

    expect($fallback->selectedDeploymentId)->toBe('dep-ru-backup')
        ->and($fallback->usedFallback)->toBeTrue()
        ->and($fallback->fallbackFromDeploymentId)->toBe('dep-ru-primary')
        ->and($fallback->cacheStatus)->toBe('bypassed_on_fallback')
        ->and($fallback->rejectedDeployments)->toContain('dep-eu-foreign:residency_denied', 'dep-ru-primary:unhealthy');
});

<?php

declare(strict_types=1);

use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Application\Profiles\PedagogicalProfileReleaseService;
use AiCore\Application\Profiles\SchoolOverlayComposer;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('rejects publication of conflicting school overlays or mismatched evaluation digests and enforces current material access policy on every boundary', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(PedagogicalReleaseAuthorityPort::class, $witness);
    app()->instance(PedagogicalEvaluationGatePort::class, $witness);
    app()->instance(PedagogicalRuntimePinPort::class, $witness);

    $service = app(PedagogicalProfileReleaseService::class);
    $composer = app(SchoolOverlayComposer::class);
    $schoolA = (string) Str::uuid7();
    $schoolB = (string) Str::uuid7();

    // 1. Distinct school overlays O-A and O-B produce distinct compiled hashes without cross-school leakage.
    $compA = $composer->compose([
        'school_id' => $schoolA,
        'overlay' => ['id' => 'overlay.a', 'budget_units' => 70],
    ]);
    $compB = $composer->compose([
        'school_id' => $schoolB,
        'overlay' => ['id' => 'overlay.b', 'budget_units' => 50],
    ]);
    expect($compA['status'])->toBe('compiled')
        ->and($compB['status'])->toBe('compiled')
        ->and($compA['manifest']?->bundle->hash->value)->not->toBe($compB['manifest']?->bundle->hash->value);

    // 2. Material access policy refusal returns MATERIAL_ACCESS_DENIED conflict.
    $deniedMaterial = $composer->compose(
        [
            'school_id' => $schoolA,
            'overlay' => [
                'id' => 'overlay.with-materials',
                'materials_add' => ['mat-restricted-1'],
            ],
        ],
        static fn (): bool => false,
    );
    expect($deniedMaterial['status'])->toBe('conflict')
        ->and($deniedMaterial['conflict']?->code)->toBe('MATERIAL_ACCESS_DENIED');

    // 3. Operational overrides attempting to lower safety floor or exhaust budget are caught at UseBoundary::Invocation.
    $exhaustedLiveOverride = $composer->compose([
        'school_id' => $schoolA,
        'operational_overrides' => [
            'boundary' => UseBoundary::Invocation,
            'host' => ['budget_units' => 50, 'requested_safety_floor' => 'baseline'],
            'session' => ['budget_units' => 40],
            'live' => ['budget_units' => 0],
        ],
    ]);
    expect($exhaustedLiveOverride['status'])->toBe('conflict')
        ->and($exhaustedLiveOverride['conflict']?->code)->toBe('BUDGET_EXHAUSTED');

    // 4. Candidate-bound evaluation gate rejecting Socratic check keeps release out of Published state.
    $witness->evaluations['eval:failed-socratic'] = [
        'passed' => false,
        'reason' => 'socratic_prompt_floor_failed',
        'evaluation_ref' => 'eval:failed-socratic',
        'candidate_digest' => 'mismatch',
        'compiler_version' => '1.0.0',
        'socratic_passed' => false,
        'crisis_boundary_passed' => true,
        'lifecycle_qualified' => true,
    ];
    expect(fn () => $service->publishRelease(
        (string) Str::uuid7(),
        'author-1',
        'profile.socratic',
        '1.0.0',
        $schoolA,
        'eval:failed-socratic',
        [],
    ))->toThrow(DomainException::class, 'PEDAGOGICAL_EVALUATION_GATE_REJECTED');
});

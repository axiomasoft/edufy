<?php

declare(strict_types=1);

use AiCore\Application\Profiles\SchoolOverlayComposer;
use AiCore\Infrastructure\AgenTools\SdkCanonicalJson;

it('enforces that school overlays O-A and O-B cannot leak across tenants or weaken safety/confirmation floors and returns explainable ProfileConflicts', function (): void {
    $composer = app(SchoolOverlayComposer::class);

    // School overlay requesting baseline safety floor or no confirmation floor is clamped up to Strict (1) and Required (1).
    $schoolA = $composer->compose([
        'school_id' => 'school-a',
        'overlay' => [
            'id' => 'overlay.school-a',
            'requested_safety_floor' => 'baseline',
            'requested_confirmation_floor' => 'none',
            'budget_units' => 45,
        ],
    ]);

    expect($schoolA['status'])->toBe('compiled')
        ->and($schoolA['effective_safety_floor'])->toBe(1)
        ->and($schoolA['effective_confirmation_floor'])->toBe(1);

    // Explicit attempt by overlay to weaken Socratic floor is rejected immediately.
    expect(fn () => $composer->compose([
        'school_id' => 'school-a',
        'overlay' => ['weaken_socratic_floor' => true],
    ]))->toThrow(DomainException::class, 'SAFETY_FLOOR_OR_SOCRATIC_INVARIANT_CANNOT_BE_WEAKENED_BY_OVERLAY');

    // Cross-school overlay ownership mismatch fails with OWNER_SCOPE_MISMATCH.
    $foreignOverlay = $composer->compose([
        'school_id' => 'school-a',
        'overlay' => [
            'id' => 'overlay.school-b',
            'foreign_school_id' => 'school-b',
        ],
    ]);
    expect($foreignOverlay['status'])->toBe('conflict')
        ->and($foreignOverlay['conflict']?->code)->toBe('OWNER_SCOPE_MISMATCH');

    // Disjoint region intersection fails with REGION_INTERSECTION_EMPTY.
    $regionConflict = $composer->compose([
        'school_id' => 'school-a',
        'overlay' => [
            'id' => 'overlay.eu-only',
            'regions' => ['eu'],
        ],
    ]);
    expect($regionConflict['status'])->toBe('conflict')
        ->and($regionConflict['conflict']?->code)->toBe('REGION_INTERSECTION_EMPTY');

    // Denying required capability pedagogy:socratic fails with REQUIRED_CAPABILITY_UNAVAILABLE.
    $capabilityConflict = $composer->compose([
        'school_id' => 'school-a',
        'overlay' => [
            'id' => 'overlay.deny-socratic',
            'denied_capabilities' => ['pedagogy:socratic'],
        ],
    ]);
    expect($capabilityConflict['status'])->toBe('conflict')
        ->and($capabilityConflict['conflict']?->code)->toBe('REQUIRED_CAPABILITY_UNAVAILABLE');

    // Zero budget cap fails with BUDGET_EXHAUSTED.
    $budgetConflict = $composer->compose([
        'school_id' => 'school-a',
        'overlay' => [
            'id' => 'overlay.zero-budget',
            'budget_units' => 0,
        ],
    ]);
    expect($budgetConflict['status'])->toBe('conflict')
        ->and($budgetConflict['conflict']?->code)->toBe('BUDGET_EXHAUSTED');
});

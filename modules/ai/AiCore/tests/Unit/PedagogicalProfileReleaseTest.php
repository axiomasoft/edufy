<?php

declare(strict_types=1);

use AgenToolsPlatform\Core\Profiles\BundleState;
use AiCore\Application\Profiles\SchoolOverlayComposer;
use AiCore\Infrastructure\AgenTools\SdkCanonicalJson;
use AiCore\Infrastructure\Unavailable\Domain\UnavailablePedagogicalEvaluationGate;
use AiCore\Infrastructure\Unavailable\Domain\UnavailablePedagogicalReleaseAuthority;
use AiCore\Infrastructure\Unavailable\Domain\UnavailablePedagogicalRuntimePin;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on default Unavailable RP1, RP2, and RP6 adapters and preserves package BundleState cases without inventing Revoked', function (): void {
    expect(fn () => (new UnavailablePedagogicalReleaseAuthority)->authorizeProfileAction('a1', 'publish', 's1', 'p1', 'v1'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailablePedagogicalEvaluationGate)->verifyCandidateEvaluation('p1', 'v1', 'dig', '1.0.0', 'eval-1'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => (new UnavailablePedagogicalRuntimePin)->verifyBoundaryAdmission('sess-1', 'p1', 'v1', 'dig', \AgenToolsPlatform\Core\Profiles\UseBoundary::Invocation))
        ->toThrow(CapabilityUnavailable::class);

    $cases = array_map(static fn (BundleState $s): string => $s->value, BundleState::cases());
    expect($cases)->toBe(['draft', 'validated', 'published', 'deprecated', 'retired']);
});

it('switches methodology packs P-A and P-B without copying teacher profile T and enforces approved multi-pack composition', function (): void {
    $composer = app(SchoolOverlayComposer::class);

    $baseSpec = [
        'school_id' => 'school-1',
        'teacher_profile' => [
            'id' => 'teacher.socratic.base',
            'version' => '1.0.0',
            'tone' => 'socratic',
            'display_name' => 'Base Socratic Teacher',
        ],
    ];

    $withPackA = $composer->compose(array_merge($baseSpec, [
        'methodology_packs' => [['id' => 'pack.question-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']],
    ]));
    $withPackB = $composer->compose(array_merge($baseSpec, [
        'methodology_packs' => [['id' => 'pack.practice-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1']],
    ]));

    expect($withPackA['status'])->toBe('compiled')
        ->and($withPackB['status'])->toBe('compiled')
        ->and($withPackA['teacher_profile_hash'])->toBe($withPackB['teacher_profile_hash'])
        ->and($withPackA['manifest']?->bundle->hash->value)->not->toBe($withPackB['manifest']?->bundle->hash->value);

    // Two packs without an approved MethodologyComposition manifest fail with METHODOLOGY_COMPOSITION_NOT_APPROVED.
    $unapprovedMulti = $composer->compose(array_merge($baseSpec, [
        'methodology_packs' => [
            ['id' => 'pack.question-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1'],
            ['id' => 'pack.practice-led', 'version' => '1.0.0', 'compatibility' => 'edufy.socratic.v1'],
        ],
    ]));

    expect($unapprovedMulti['status'])->toBe('conflict')
        ->and($unapprovedMulti['conflict']?->code)->toBe('METHODOLOGY_COMPOSITION_NOT_APPROVED');
});

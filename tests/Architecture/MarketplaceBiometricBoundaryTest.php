<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File as FileFacade;
use Marketplace\Contracts\LiveRecordingBoundary;
use Marketplace\Infrastructure\Live\LiveRecordingBoundaryManifest;

it('forbids marketplace live code from referencing biometric consumer contracts by name', function (): void {
    $forbidden = LiveRecordingBoundaryManifest::forbiddenBiometricConsumers();
    expect($forbidden)->not->toBeEmpty();

    $violations = [];
    foreach (FileFacade::allFiles(base_path('modules/commerce/Marketplace')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = FileFacade::get($file->getPathname());
        foreach ($forbidden as $contract) {
            if (str_contains($source, $contract)) {
                $violations[] = str_replace(base_path().'/', '', $file->getPathname()).':'.$contract;
            }
        }
    }

    $allowed = [
        'modules/commerce/Marketplace/src/Contracts/LiveRecordingBoundary.php',
        'modules/commerce/Marketplace/src/Infrastructure/Live/LiveRecordingBoundaryManifest.php',
    ];

    $violations = array_values(array_filter(
        $violations,
        fn (string $entry): bool => ! in_array(explode(':', $entry)[0], $allowed, true),
    ));

    expect($violations)->toBe([]);
});

it('documents forbidden biometric consumers on the boundary contract', function (): void {
    expect(LiveRecordingBoundary::class)->toBeInterface();
    expect(method_exists(LiveRecordingBoundary::class, 'forbiddenBiometricConsumers'))->toBeTrue();
});

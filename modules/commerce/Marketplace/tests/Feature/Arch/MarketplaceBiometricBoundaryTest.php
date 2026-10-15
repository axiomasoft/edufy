<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File as FileFacade;
use Marketplace\Contracts\LiveRecordingBoundary;
use Marketplace\Infrastructure\Live\LiveRecordingBoundaryManifest;

// C4.1: relocated from tests/Architecture/MarketplaceBiometricBoundaryTest.php (module-relative paths).
it('forbids marketplace live code from referencing biometric consumer contracts by name', function (): void {
    $forbidden = LiveRecordingBoundaryManifest::forbiddenBiometricConsumers();
    expect($forbidden)->not->toBeEmpty();

    $module = dirname(__DIR__, 3);
    $violations = [];
    $scanned = 0;
    foreach (FileFacade::allFiles($module) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $scanned++;
        $source = FileFacade::get($file->getPathname());
        foreach ($forbidden as $contract) {
            if (str_contains($source, $contract)) {
                $violations[] = 'modules/commerce/Marketplace/'.str_replace($module.'/', '', $file->getPathname()).':'.$contract;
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

    expect($scanned)->toBeGreaterThan(0)
        ->and($violations)->toBe([]);
});

it('documents forbidden biometric consumers on the boundary contract', function (): void {
    expect(interface_exists(LiveRecordingBoundary::class))->toBeTrue(); // arch toBeInterface() needs the root Pest arch plugin
    expect(method_exists(LiveRecordingBoundary::class, 'forbiddenBiometricConsumers'))->toBeTrue();
});

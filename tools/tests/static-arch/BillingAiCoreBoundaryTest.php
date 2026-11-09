<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;

it('forbids Billing from importing AiCore domain models', function (): void {
    $violations = [];
    $scanned = 0;

    foreach (File::allFiles(base_path('modules/commerce/Billing/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        $scanned++;
        $source = File::get($file->getPathname());

        if (preg_match('/\buse\s+AiCore\\\\Domain\\\\Models\\\\/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($scanned > 0)->toBe(true)->and($violations)->toBe([]);
});

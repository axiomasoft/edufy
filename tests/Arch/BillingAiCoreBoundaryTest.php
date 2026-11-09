<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('forbids Billing from importing AiCore domain models', function (): void {
    $violations = [];

    foreach (File::allFiles(base_path('modules/commerce/Billing/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        $source = File::get($file->getPathname());

        if (preg_match('/\buse\s+AiCore\\\\Domain\\\\Models\\\\/', $source) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

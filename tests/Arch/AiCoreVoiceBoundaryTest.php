<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('forbids voice provider SDK imports outside AiCore Infrastructure/Voice', function (): void {
    $allowPrefix = 'modules/ai/AiCore/src/Infrastructure/Voice/';
    $patterns = [
        '/\buse\s+Loqum\\\\/',
        '/\bnamespace\s+Loqum\\\\/',
        '/\bLoqum\\\\SDK\\\\/',
    ];
    $violations = [];

    foreach (File::allFiles(base_path('Modules')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        if (str_starts_with($path, $allowPrefix)) {
            continue;
        }

        $source = File::get($file->getPathname());
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $source) === 1) {
                $violations[] = $path;

                break;
            }
        }
    }

    expect($violations)->toBe([]);
});

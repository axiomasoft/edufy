<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('keeps generative video and content tables out of the interactive contour', function (): void {
    $roots = [
        base_path('modules/ai/AiCore/src/Application/Interactive'),
        base_path('modules/ai/AiCore/src/Domain/Sessions'),
    ];
    $needles = [
        'VideoGenAdapter',
        'ContentStudio\\Domain\\',
        'CntModule',
        'CntCourse',
        'VidAsset',
        "table('cnt_",
        "table('vid_",
    ];
    $violations = [];

    foreach ($roots as $root) {
        foreach (File::allFiles($root) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = File::get($file->getPathname());
            foreach ($needles as $needle) {
                if (str_contains($source, $needle)) {
                    $violations[] = $file->getRelativePathname().' '.$needle;
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

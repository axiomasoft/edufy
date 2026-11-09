<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('forbids foreign module model imports inside AiCore', function (): void {
    $patterns = [
        '/\buse\s+Journal\\\\Domain\\\\Models\\\\/',
        '/\buse\s+SchoolOrg\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Contingent\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Timetable\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Files\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Identity\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Billing\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Moderation\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Social\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Clubs\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Library\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Tutoring\\\\Domain\\\\Models\\\\/',
        '/\buse\s+ContentStudio\\\\Domain\\\\Models\\\\/',
        '/\buse\s+Analytics\\\\Domain\\\\Models\\\\/',
    ];

    $violations = [];

    foreach (File::allFiles(base_path('modules/ai/AiCore/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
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

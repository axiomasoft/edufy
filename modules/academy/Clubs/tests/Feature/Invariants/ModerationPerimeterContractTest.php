<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv89 keeps Clubs away from moderation carriers outside ports', function (): void {
    $matches = [];

    foreach (File::allFiles(base_path('modules/academy/Clubs/src')) as $file) {
        $source = File::get($file->getPathname());
        if (preg_match('/\bmod_[a-z_]+\b|\bModKit\b/', $source) === 1) {
            $matches[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($matches)->toBe([]);
});

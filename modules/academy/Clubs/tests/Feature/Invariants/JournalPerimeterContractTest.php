<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv89 keeps Clubs away from journal and timetable domain carriers', function (): void {
    $matches = [];

    foreach (File::allFiles(base_path('modules/academy/Clubs/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/\bJournal\\\\Domain\\\\|\bTimetable\\\\|\b(?:jrn|sch)_/', $source) === 1) {
            $matches[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($matches)->toBe([]);
});

it('allows journal access only through Journal contracts', function (): void {
    $allowed = [];

    foreach (File::allFiles(base_path('modules/academy/Clubs/src')) as $file) {
        $source = File::get($file->getPathname());
        if (preg_match('/Journal\\\\Contracts\\\\/', $source) === 1) {
            $allowed[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($allowed)->not->toBe([]);
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('Inv89 keeps Clubs away from journal and timetable domain carriers', function (): void {
    $matches = [];

    foreach (File::allFiles((dirname(__DIR__, 3).'/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = File::get($file->getPathname());
        if (preg_match('/\bJournal\\\\Domain\\\\|\bTimetable\\\\|\b(?:jrn|sch)_/', $source) === 1) {
            $matches[] = str_replace(dirname(__DIR__, 6).'/', '', $file->getPathname());
        }
    }

    expect($matches)->toBe([]);
});

it('reaches the school journal only through the Clubs school ports', function (): void {
    $allowed = [];

    foreach (File::allFiles((dirname(__DIR__, 3).'/src')) as $file) {
        $source = File::get($file->getPathname());
        if (preg_match('/Clubs\\\\Application\\\\Ports\\\\School\\\\/', $source) === 1) {
            $allowed[] = str_replace(dirname(__DIR__, 6).'/', '', $file->getPathname());
        }
    }

    expect($allowed)->not->toBe([]);
});

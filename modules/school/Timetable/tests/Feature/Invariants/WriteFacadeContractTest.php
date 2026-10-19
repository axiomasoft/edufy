<?php

declare(strict_types=1);

it('writes timetable entries and lesson changes only through the timetable writer', function (): void {
    $root = dirname(__DIR__, 6);
    $directWrites = [];

    $sources = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root.'/modules/school/Timetable/src', FilesystemIterator::SKIP_DOTS),
    );

    foreach ($sources as $source) {
        if ($source->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($source->getPathname());

        if ($contents === false || str_ends_with($source->getPathname(), '/Application/TimetableWriter.php')) {
            continue;
        }

        if (preg_match('/(?:TimetableEntry|LessonChange)::query\(\)->create\s*\(/', $contents) === 1) {
            $directWrites[] = str_replace($root.'/', '', $source->getPathname());
        }
    }

    expect($directWrites)->toBe([]);
});

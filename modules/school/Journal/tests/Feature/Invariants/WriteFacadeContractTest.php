<?php

declare(strict_types=1);

use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Contracts\TermMarkFinalizer;

it('Inv1 and Inv21 expose journal writes only through public contracts', function (): void {
    foreach ([MarkWriter::class, TermMarkFinalizer::class, AttendanceWriter::class, SubmissionWriter::class] as $contract) {
        expect(app($contract))->toBeInstanceOf($contract);
    }

    $violations = [];
    $domainFiles = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(dirname(base_path(), 2).'/modules/school/Journal/src/Domain', FilesystemIterator::SKIP_DOTS),
    );

    foreach ($domainFiles as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($file->getPathname());
        if ($contents !== false && preg_match('/(?:Mark|Submission|Attendance|Assignment)::query\(\)->[^;]*(?:create|update|delete)\s*\(/', $contents) === 1) {
            $violations[] = str_replace(dirname(base_path(), 2).'/', '', $file->getPathname());
        }
    }

    expect($violations)->toBe([]);
});

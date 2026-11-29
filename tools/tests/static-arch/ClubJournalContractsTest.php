<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;

/** Preserve the removed root ClubJournalContractsTest negatives without loading another owner's code. */
function clubJournalForbiddenPatterns(string $source): array
{
    $violations = [];
    foreach ([
        'journal_domain' => '/\bJournal\\\\Domain\\\\Models\\\\/',
        'timetable' => '/\bTimetable\\\\/',
        'foreign_sql' => '/\b(?:jrn|sch)_/',
    ] as $rule => $pattern) {
        if (preg_match($pattern, $source) === 1) {
            $violations[] = $rule;
        }
    }

    return $violations;
}

it('retains the Clubs Journal dependency and Timetable exclusions in the module map and deptrac', function (): void {
    $map = File::get(base_path('docs/architecture/reference/module-map.md'));
    expect(preg_match('/```json\s*(\{.*?\})\s*```/s', $map, $json))->toBe(1);
    $modules = array_column(json_decode($json[1], true, flags: JSON_THROW_ON_ERROR)['modules'], null, 'name');
    $dependencies = $modules['Clubs']['depends_on'];
    expect(in_array('Journal', $dependencies, true))->toBe(true);
    expect(in_array('Timetable', $dependencies, true))->toBe(false);

    $deptrac = File::get(base_path('deptrac.yaml'));
    expect(preg_match('/^    Clubs: \[([^\]]+)\]$/m', $deptrac, $clubs))->toBe(1);
    $layers = array_map('trim', explode(',', $clubs[1]));
    expect(in_array('JournalContracts', $layers, true))->toBe(true);
    foreach (['Timetable', 'TimetableContracts', 'Journal'] as $forbidden) {
        expect(in_array($forbidden, $layers, true))->toBe(false);
    }

    // Clubs joined the school service: Journal is a same-service package the local ports read through its contracts;
    // Timetable stays outside the Clubs package boundary.
    $composer = json_decode(File::get(base_path('modules/school/Clubs/composer.json')), true, flags: JSON_THROW_ON_ERROR);
    expect(array_key_exists('edufy/journal', $composer['require']))->toBe(true);
    expect(array_key_exists('edufy/timetable', $composer['require']))->toBe(false);
});

it('keeps every Clubs source free of Journal models Timetable namespaces and foreign school SQL', function (): void {
    $scanned = 0;
    $violations = [];
    foreach (File::allFiles(base_path('modules/school/Clubs/src')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $scanned++;
        foreach (clubJournalForbiddenPatterns(File::get($file->getPathname())) as $rule) {
            $violations[] = $file->getPathname().': '.$rule;
        }
    }
    expect($scanned > 0)->toBe(true)->and($violations)->toBe([]);
});

it('routes overlap and materialization through the local school ports and overlap policy', function (): void {
    $overlap = File::get(base_path('modules/school/Clubs/src/Application/Overlap/LessonOverlapCheck.php'));
    $materializer = File::get(base_path('modules/school/Clubs/src/Application/Materialization/MaterializeClubSessionsJob.php'));
    expect($overlap)->toContain('Clubs\Application\Ports\School\StudentLessonReader')
        ->and($overlap)->toContain('Clubs\Application\Ports\School\SchoolIntervals');
    expect($materializer)->toContain('Clubs\Application\Overlap\LessonOverlapCheck');
    expect($overlap)->not->toContain('Journal\Domain\Models');
    expect($overlap)->not->toContain('Timetable\\');
    expect($materializer)->not->toContain('Timetable\\');
    expect(clubJournalForbiddenPatterns($overlap))->toBe([]);
    expect(clubJournalForbiddenPatterns($materializer))->toBe([]);
});

it('detects each original forbidden Journal Timetable and SQL dependency sample', function (): void {
    foreach ([
        ['use Journal\Domain\Models\ClassSession;', 'journal_domain'],
        ['use Timetable\Contracts\LessonWindowReader;', 'timetable'],
        ["DB::table('jrn_attendance')", 'foreign_sql'],
        ["DB::table('sch_timetable_entries')", 'foreign_sql'],
    ] as [$source, $rule]) {
        expect(clubJournalForbiddenPatterns($source))->toBe([$rule]);
    }
    expect(clubJournalForbiddenPatterns('use Clubs\Application\Ports\School\StudentLessonReader;'))->toBe([]);
});

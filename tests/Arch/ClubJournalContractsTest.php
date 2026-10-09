<?php

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Support\Facades\File;
use Journal\Contracts\StudentLessonReader;
use Journal\Infrastructure\StudentLessonReader as StudentLessonReaderImpl;
use Tests\TestCase;

final class ClubJournalContractsTest extends TestCase
{
    public function test_clubs_depends_on_journal_only_through_contracts_in_map_and_deptrac(): void
    {
        $map = file_get_contents(base_path('docs/03_Dev/design/19_MODULE_MAP.md'));
        preg_match('/```json\s*(\{.*?\})\s*```/s', $map, $json);
        $modules = array_column(json_decode($json[1], true, flags: JSON_THROW_ON_ERROR)['modules'], null, 'name');

        self::assertContains('Journal', $modules['Clubs']['depends_on']);
        self::assertNotContains('Timetable', $modules['Clubs']['depends_on']);

        $deptrac = file_get_contents(base_path('deptrac.yaml'));
        self::assertSame(1, preg_match('/^    Clubs: \[([^\]]+)\]$/m', $deptrac, $clubs));
        $clubDependencies = array_map('trim', explode(',', $clubs[1]));
        self::assertContains('JournalContracts', $clubDependencies);
        self::assertNotContains('Timetable', $clubDependencies);
        self::assertNotContains('TimetableContracts', $clubDependencies);
        self::assertNotContains('Journal', $clubDependencies);
    }

    public function test_clubs_source_never_reaches_journal_domain_timetable_or_foreign_sql(): void
    {
        foreach (File::allFiles(base_path('modules/academy/Clubs/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\bJournal\\\\Domain\\\\Models\\\\/', $source, $file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\bTimetable\\\\/', $source, $file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\b(?:jrn|sch)_/', $source, $file->getPathname());
        }
    }

    public function test_overlap_and_materialization_consume_journal_contracts_indirectly(): void
    {
        $overlap = file_get_contents(base_path('modules/academy/Clubs/src/Application/Overlap/LessonOverlapCheck.php'));
        $materializer = file_get_contents(base_path('modules/academy/Clubs/src/Application/Materialization/MaterializeClubSessionsJob.php'));

        self::assertStringContainsString('Journal\\Contracts\\StudentLessonReader', $overlap);
        self::assertStringContainsString('LessonOverlapCheck', $materializer);
        self::assertStringNotContainsString('Journal\\Domain\\Models', $overlap);
        self::assertStringNotContainsString('Timetable\\', $overlap);
        self::assertStringNotContainsString('Timetable\\', $materializer);
    }

    public function test_journal_binds_scoped_student_lesson_reader_to_owner_implementation(): void
    {
        $resolved = $this->app->make(StudentLessonReader::class);

        self::assertInstanceOf(StudentLessonReaderImpl::class, $resolved);
    }

    public function test_forbidden_dependency_patterns_would_fail_the_arch_gate(): void
    {
        $forbidden = [
            'use Journal\\Domain\\Models\\ClassSession;',
            'use Timetable\\Contracts\\LessonWindowReader;',
            "DB::table('jrn_attendance')",
            "DB::table('sch_timetable_entries')",
        ];
        $sample = implode("\n", $forbidden);

        self::assertMatchesRegularExpression('/\bJournal\\\\Domain\\\\Models\\\\/', $sample);
        self::assertMatchesRegularExpression('/\bTimetable\\\\/', $sample);
        self::assertMatchesRegularExpression('/\b(?:jrn|sch)_/', $sample);
    }
}

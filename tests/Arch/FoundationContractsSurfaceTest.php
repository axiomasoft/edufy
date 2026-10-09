<?php

declare(strict_types=1);

namespace Tests\Arch;

use Edufy\Kernel\Support\ModulePath;
use Files\Contracts\AttachFile;
use Files\Contracts\FileData;
use Files\Contracts\Hold;
use Files\Contracts\PublishFile;
use Files\Contracts\ReleaseHold;
use Files\Contracts\ResolveDownload;
use Files\Contracts\UploadFile;
use Illuminate\Support\Facades\File;
use Journal\Contracts\AssignmentData;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use ReflectionNamedType;
use SchoolOrg\Contracts\JournalPeriodData;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\SchoolClassData;
use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Contracts\SchoolData;
use SchoolOrg\Contracts\SchoolReader;
use Tests\TestCase;

final class FoundationContractsSurfaceTest extends TestCase
{
    /** @var list<string> */
    private const FOUNDATION_MODULES = ['Files', 'SchoolOrg', 'Contingent', 'Timetable', 'Journal'];

    public function test_foundation_contracts_do_not_expose_owner_models_or_eloquent(): void
    {
        $leaks = [];
        foreach (self::FOUNDATION_MODULES as $module) {
            foreach (File::allFiles(ModulePath::resolve(base_path(), "{$module}/src/Contracts")) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                $path = str_replace(base_path().'/', '', $file->getPathname());
                if (preg_match('/\\\\Domain\\\\Models\\\\/', $source) === 1) {
                    $leaks[] = $path.': Domain\\Models';
                }
                if (preg_match('/Illuminate\\\\Database\\\\Eloquent\\\\/', $source) === 1) {
                    $leaks[] = $path.': Eloquent';
                }
                if (preg_match('/\\\\Domain\\\\Enums\\\\/', $source) === 1) {
                    $leaks[] = $path.': Domain\\Enums';
                }
            }
        }

        self::assertSame([], $leaks);
    }

    public function test_files_public_enums_live_in_contracts_not_domain(): void
    {
        $legacyEnums = glob(base_path('modules/files/Files/src/Domain/Enums/*.php')) ?: [];
        self::assertSame([], $legacyEnums);
        self::assertFileExists(base_path('modules/files/Files/src/Contracts/AttachmentKind.php'));
        self::assertFileExists(base_path('modules/files/Files/src/Contracts/ScanStatus.php'));
        self::assertFileExists(base_path('modules/files/Files/src/Contracts/FileVisibility.php'));
        self::assertFileExists(base_path('modules/files/Files/src/Contracts/FileData.php'));
    }

    public function test_public_reader_and_writer_methods_return_typed_facts(): void
    {
        self::assertSame(SchoolData::class, $this->namedReturn(SchoolReader::class, 'get'));
        self::assertSame(SchoolClassData::class, $this->namedReturn(SchoolClassReader::class, 'get'));
        self::assertSame(JournalPeriodData::class, $this->namedReturn(JournalSubjectReader::class, 'termPeriod'));
        self::assertSame('array', $this->namedReturn(JournalSubjectReader::class, 'subjects'));
        self::assertSame(FileData::class, $this->namedReturn(UploadFile::class, 'upload'));
        self::assertSame(FileData::class, $this->namedReturn(AttachFile::class, 'attach'));
        self::assertSame(FileData::class, $this->namedReturn(PublishFile::class, 'publish'));
        self::assertSame(FileData::class, $this->namedReturn(ResolveDownload::class, 'resolve'));
        self::assertSame(FileData::class, $this->namedReturn(Hold::class, 'hold'));
        self::assertSame(FileData::class, $this->namedReturn(ReleaseHold::class, 'release'));
        self::assertSame(AssignmentData::class, $this->namedReturn(AssignmentWriter::class, 'issue'));

        $issue = new \ReflectionMethod(AssignmentWriter::class, 'issue');
        $input = $issue->getParameters()[0]->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $input);
        self::assertSame(AssignmentInput::class, $input->getName());
    }

    public function test_journal_does_not_import_schoolorg_or_contingent_owner_models(): void
    {
        $leaks = [];
        foreach (File::allFiles(base_path('modules/school/Journal/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            $path = str_replace(base_path().'/', '', $file->getPathname());
            if (preg_match('/SchoolOrg\\\\Domain\\\\Models\\\\/', $source) === 1) {
                $leaks[] = $path.': SchoolOrg\\Domain\\Models';
            }
            if (preg_match('/Contingent\\\\Domain\\\\Models\\\\/', $source) === 1) {
                $leaks[] = $path.': Contingent\\Domain\\Models';
            }
        }

        self::assertSame([], $leaks);
    }

    public function test_foreign_modules_do_not_import_files_owner_model(): void
    {
        $leaks = [];
        foreach (File::allFiles(base_path('Modules')) as $file) {
            if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/')) {
                continue;
            }
            $path = str_replace(base_path().'/', '', $file->getPathname());
            if (str_starts_with($path, 'modules/files/Files/')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (preg_match('/Files\\\\Domain\\\\Models\\\\/', $source) === 1 || preg_match('/Files\\\\Domain\\\\Enums\\\\/', $source) === 1) {
                $leaks[] = $path;
            }
        }

        self::assertSame([], $leaks);
    }

    public function test_a_leaked_owner_model_in_contracts_would_fail_the_gate(): void
    {
        $sample = "use Files\\Domain\\Models\\File;\npublic function upload(): File\n";

        self::assertMatchesRegularExpression('/\\\\Domain\\\\Models\\\\/', $sample);
    }

    private function namedReturn(string $class, string $method): string
    {
        $type = (new \ReflectionMethod($class, $method))->getReturnType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);

        return $type->getName();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Arch;

use Edufy\Kernel\Support\ModulePath;
use Files\Contracts\AttachmentRetentionFacts;
use Illuminate\Support\Facades\File;
use Messenger\Contracts\ChannelKind;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Tests\TestCase;

final class RemainingContractsSurfaceTest extends TestCase
{
    /** @var list<string> */
    private const CONTRACT_MODULES = ['Messenger', 'Notifications', 'Analytics', 'Government', 'Moderation'];

    public function test_remaining_module_contracts_do_not_expose_owner_models_or_domain_enums(): void
    {
        $leaks = [];
        foreach (self::CONTRACT_MODULES as $module) {
            $contractsPath = ModulePath::resolve(base_path(), "{$module}/src/Contracts");
            if (! is_dir($contractsPath)) {
                continue;
            }
            foreach (File::allFiles($contractsPath) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                $path = str_replace(base_path().'/', '', $file->getPathname());
                if (preg_match('/\\\\Domain\\\\Models\\\\/', $source) === 1) {
                    $leaks[] = $path.': Domain\\Models';
                }
                if (preg_match('/\\\\Domain\\\\Enums\\\\/', $source) === 1) {
                    $leaks[] = $path.': Domain\\Enums';
                }
                if (preg_match('/Illuminate\\\\Database\\\\Eloquent\\\\/', $source) === 1) {
                    $leaks[] = $path.': Eloquent';
                }
            }
        }

        self::assertSame([], $leaks);
        self::assertTrue(enum_exists(ChannelKind::class));
        self::assertTrue(enum_exists(NotificationChannel::class));
        self::assertTrue(enum_exists(NotificationCategory::class));
        self::assertFalse(class_exists('Messenger\\Domain\\Enums\\ChannelKind', false));
        self::assertFalse(class_exists('Notifications\\Domain\\Enums\\NotificationChannel', false));
        self::assertFalse(class_exists('Notifications\\Domain\\Enums\\NotificationCategory', false));
    }

    public function test_platform_does_not_import_product_internal_models(): void
    {
        $leaks = [];
        $patterns = [
            '/\buse\s+Files\\\\Domain\\\\Models\\\\/',
            '/\buse\s+Messenger\\\\Domain\\\\Models\\\\/',
            '/\buse\s+Moderation\\\\Domain\\\\Models\\\\/',
            '/\buse\s+Notifications\\\\Domain\\\\Models\\\\/',
            '/\buse\s+Analytics\\\\Domain\\\\Models\\\\/',
            '/\buse\s+Government\\\\Domain\\\\Models\\\\/',
        ];
        foreach (File::allFiles(base_path('modules/platform/Platform/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            $path = str_replace(base_path().'/', '', $file->getPathname());
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $source) === 1) {
                    $leaks[] = $path;
                    break;
                }
            }
        }

        self::assertSame([], $leaks);
    }

    public function test_contentstudio_does_not_import_aicore_lifecycle_internals(): void
    {
        $leaks = [];
        foreach (File::allFiles(base_path('modules/content/ContentStudio/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            $path = str_replace(base_path().'/', '', $file->getPathname());
            if (preg_match('/AiCore\\\\Infrastructure\\\\Lifecycle\\\\/', $source) === 1) {
                $leaks[] = $path;
            }
        }

        self::assertSame([], $leaks);
        self::assertFalse(trait_exists('AiCore\\Infrastructure\\Lifecycle\\Concerns\\PurgesRowsByRetentionDays', false));
    }

    public function test_files_exposes_attachment_retention_facts_contract(): void
    {
        self::assertTrue(interface_exists(AttachmentRetentionFacts::class));
    }

    public function test_government_jurisdiction_service_does_not_import_school_model(): void
    {
        $source = file_get_contents(base_path('modules/government/Government/src/Domain/Ministry/Services/SchoolJurisdictionService.php'));

        self::assertDoesNotMatchRegularExpression('/SchoolOrg\\\\Domain\\\\Models\\\\School/', $source);
        self::assertMatchesRegularExpression('/SchoolOrg\\\\Contracts\\\\SchoolMinistryDenormWriter/', $source);
    }
}

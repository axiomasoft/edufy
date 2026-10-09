<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Isolation;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Support\ModulePath;
use Illuminate\Support\Facades\File;
use Platform\Infrastructure\Composition\OwnerAdmission;
use ReflectionClass;

/** Explicit isolation perimeter for communications invariant 80 (D101). */
final class CommunicationsPerimeterModelList
{
    /** @var list<class-string>|null */
    private static ?array $cached = null;

    /** @return list<class-string> */
    private static function explicitModels(): array
    {
        return [
            'Messenger\\Domain\\Models\\ChannelMeta',
            'Messenger\\Domain\\Models\\HeldMessage',
            'Messenger\\Domain\\Models\\ModerationRecord',
            'Messenger\\Domain\\Models\\BridgeEvent',
            'Social\\Domain\\Models\\PostMeta',
            'Social\\Domain\\Models\\Poll',
            'Social\\Domain\\Models\\PollVote',
            'Moderation\\Domain\\Models\\Report',
            'Moderation\\Domain\\Models\\Sanction',
            'Moderation\\Domain\\Models\\Appeal',
            'Showcase\\Domain\\Models\\EnrollmentRequest',
            'Analytics\\Domain\\Models\\ParentDigest',
        ];
    }

    /** @return list<class-string> */
    public static function models(): array
    {
        OwnerAdmission::require('platform.isolation.source_audit');
        if (self::$cached !== null) {
            return self::$cached;
        }

        $discovered = [];
        foreach (['Messenger', 'Social', 'Moderation', 'Showcase', 'Analytics'] as $module) {
            foreach (File::allFiles(ModulePath::resolve(base_path(), $module)) as $file) {
                if (! str_contains($file->getPathname(), '/src/Domain/Models/') || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                if (! is_string($source) || ! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
                    continue;
                }
                $class = $namespace[1].'\\'.$file->getBasename('.php');
                if (! class_exists($class)) {
                    continue;
                }
                if ((new ReflectionClass($class))->getAttributes(PersonalData::class) === []) {
                    continue;
                }
                $discovered[] = $class;
            }
        }

        self::$cached = array_values(array_unique([...self::explicitModels(), ...$discovered]));

        return self::$cached;
    }

    /** @return list<string> */
    public static function scanForViolations(string $source): array
    {
        $violations = [];
        foreach (self::models() as $model) {
            $short = class_basename($model);
            if (preg_match('/\b'.preg_quote($short, '/').'\b/', $source) === 1
                || str_contains($source, $model)) {
                $violations[] = $model;
            }
        }

        return $violations;
    }
}

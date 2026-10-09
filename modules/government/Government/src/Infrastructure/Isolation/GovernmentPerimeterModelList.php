<?php

declare(strict_types=1);

namespace Government\Infrastructure\Isolation;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Support\ModulePath;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use ReflectionClass;

/**
 * Explicit isolation perimeter for government invariant 80 (D101/D140, not prefix grep).
 *
 * Foreign carriers are named as strings. Importing their classes would make Government
 * depend on AiCore, Billing and Platform isolation, which the module map does not allow.
 */
final class GovernmentPerimeterModelList
{
    /** @var list<class-string>|null */
    private static ?array $cached = null;

    /** @return list<string> */
    public static function tableTokens(): array
    {
        return [
            'idt_knowledge_map',
            'idt_student_profiles',
            'kb_pretraining_completions',
        ];
    }

    /** @return list<class-string> */
    private static function explicitModels(): array
    {
        return [
            'AiCore\\Domain\\Models\\AiTask',
            'AiCore\\Domain\\Models\\AiTaskPayload',
            'AiCore\\Domain\\Models\\AiTaskSlot',
            'AiCore\\Domain\\Models\\AiRecommendation',
            'AiCore\\Domain\\Models\\AiLessonSummary',
            'AiCore\\Domain\\Models\\AiCrisisEvent',
            'AiCore\\Domain\\Models\\KnowledgeMapEntry',
            'ContentStudio\\Domain\\Knowledge\\Models\\KbPretrainingCompletion',
            'Billing\\Domain\\Models\\CreditAccount',
            'Billing\\Domain\\Models\\Invoice',
            'Billing\\Domain\\Models\\Payment',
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

    /**
     * @param  list<string>  $modules
     * @return list<class-string>
     */
    private static function personalDataModels(array $modules): array
    {
        $discovered = [];
        foreach ($modules as $module) {
            $root = ModulePath::resolve(base_path(), $module);
            if (! is_dir($root)) {
                continue;
            }
            foreach (File::allFiles($root) as $file) {
                if (! str_contains($file->getPathname(), '/src/Domain/Models/') || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                if (! is_string($source) || ! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
                    continue;
                }
                $class = $namespace[1].'\\'.$file->getBasename('.php');
                if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                    continue;
                }
                if ((new ReflectionClass($class))->getAttributes(PersonalData::class) === []) {
                    continue;
                }
                $discovered[] = $class;
            }
        }

        return $discovered;
    }

    /** @return list<class-string> */
    private static function discoverModelsByTablePrefix(string $prefix): array
    {
        $discovered = [];
        foreach (File::allFiles(base_path('Modules')) as $file) {
            $pathname = $file->getPathname();
            if ($file->getExtension() !== 'php' || ! str_contains($pathname, '/src/') || ! str_contains($pathname, '/Models/')) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if (! is_string($source) || ! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
                continue;
            }

            $class = $namespace[1].'\\'.$file->getBasename('.php');
            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            $table = (new $class)->getTable();
            if (str_starts_with($table, $prefix)) {
                $discovered[] = $class;
            }
        }

        return $discovered;
    }

    /** @return list<class-string> */
    public static function models(): array
    {
        GovernmentAdmission::require('government.perimeter.discovery');
        if (self::$cached !== null) {
            return self::$cached;
        }

        self::$cached = array_values(array_unique([
            ...self::explicitModels(),
            ...self::personalDataModels(['AiCore', 'Billing', 'Messenger', 'Social', 'Moderation', 'Showcase', 'Analytics']),
            ...self::discoverModelsByTablePrefix(prefix: 'mkt_'),
            ...self::discoverModelsByTablePrefix(prefix: 'tut_'),
            ...self::discoverModelsByTablePrefix(prefix: 'crs_'),
        ]));

        return self::$cached;
    }

    public static function isForbiddenModel(string $modelClass): bool
    {
        return in_array($modelClass, self::models(), true);
    }

    /**
     * @param  list<class-string|string>|null  $modelsOverride
     * @return list<string>
     */
    public static function scanForViolations(string $source, ?array $modelsOverride = null): array
    {
        $violations = [];
        $models = $modelsOverride ?? self::models();

        foreach ($models as $model) {
            $short = class_basename($model);
            if (preg_match('/\b'.preg_quote($short, '/').'\b/', $source) === 1
                || str_contains($source, $model)) {
                $violations[] = $model;
            }
        }

        if ($modelsOverride === null) {
            foreach (self::tableTokens() as $token) {
                if (str_contains($source, $token)) {
                    $violations[] = $token;
                }
            }
        }

        return array_values(array_unique($violations));
    }
}

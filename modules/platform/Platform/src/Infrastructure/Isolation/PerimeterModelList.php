<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Isolation;

use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Support\Facades\File;
use Platform\Infrastructure\Composition\OwnerAdmission;
use ReflectionClass;

/** Explicit isolation perimeter for invariant 80 (inv. 77/80, P8.6). */
final class PerimeterModelList
{
    /** @var list<class-string>|null */
    private static ?array $cached = null;

    /** @return list<class-string> */
    public static function explicit(): array
    {
        return self::explicitModels();
    }

    /** @return list<class-string> */
    private static function explicitModels(): array
    {
        return [
            'AiCore\\Domain\\Models\\KnowledgeMapEntry',
            'AiCore\\Domain\\Models\\AiRecommendation',
            'AiCore\\Domain\\Models\\AiLessonSummary',
            'AiCore\\Domain\\Models\\AiCrisisEvent',
            'AiCore\\Domain\\Models\\AiTaskPayload',
            'AiCore\\Domain\\Models\\AiPrimaryCollection',
            'AiCore\\Domain\\Sessions\\Models\\AiSession',
            'AiCore\\Domain\\Sessions\\Models\\AiVlmResult',
            // kb_pretraining_completions (inv. 80 explicit list, D101)
            'ContentStudio\\Domain\\Knowledge\\Models\\KbPretrainingCompletion',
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
        foreach (File::allFiles(base_path('modules/ai/AiCore')) as $file) {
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

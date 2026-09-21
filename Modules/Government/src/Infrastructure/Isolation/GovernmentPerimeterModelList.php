<?php

declare(strict_types=1);

namespace Government\Infrastructure\Isolation;

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\AiTaskSlot;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Billing\Infrastructure\Isolation\BillingPerimeterModelList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Platform\Infrastructure\Isolation\CommunicationsPerimeterModelList;
use Platform\Infrastructure\Isolation\PerimeterModelList;
use ReflectionClass;

/** Explicit isolation perimeter for government invariant 80 (D101/D140, not prefix grep). */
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
    private static function aiSchoolIdNullCarriers(): array
    {
        return [
            AiTask::class,
            AiTaskPayload::class,
            AiTaskSlot::class,
            AiRecommendation::class,
            AiLessonSummary::class,
            AiCrisisEvent::class,
            KnowledgeMapEntry::class,
        ];
    }

    /**
     * @return list<class-string>
     */
    private static function discoverModelsByTablePrefix(string $prefix): array
    {
        $discovered = [];
        foreach (File::allFiles(base_path('Modules')) as $file) {
            if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/Domain/Models/')) {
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
        if (self::$cached !== null) {
            return self::$cached;
        }

        self::$cached = array_values(array_unique([
            ...PerimeterModelList::models(),
            ...CommunicationsPerimeterModelList::models(),
            ...BillingPerimeterModelList::models(),
            ...self::aiSchoolIdNullCarriers(),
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

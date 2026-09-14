<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\Lifecycle\RegistryImpl;

function personalDataModels(): array
{
    $models = [];
    foreach (File::allFiles(base_path('Modules')) as $file) {
        if (! str_contains($file->getPathname(), '/src/Domain/Models/') || $file->getExtension() !== 'php') {
            continue;
        }
        $source = file_get_contents($file->getPathname());
        if (! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
            continue;
        }
        $class = $namespace[1].'\\'.$file->getBasename('.php');
        if (! class_exists($class)) {
            continue;
        }
        if ((new ReflectionClass($class))->getAttributes(PersonalData::class) !== []) {
            $models[] = $class;
        }
    }

    return $models;
}

it('covers every current personal-data model with its registered retention policy', function (): void {
    $registry = app(DataLifecycleRegistry::class);
    $models = personalDataModels();
    expect(count($models))->toBeGreaterThanOrEqual(3);
    foreach ($models as $model) {
        expect($registry->policyFor($model)->model())->toBe($model);
    }
});

it('fails coverage when any actual personal-data policy is removed', function (): void {
    $models = personalDataModels();
    $registry = new RegistryImpl(container: app());
    foreach (array_slice($models, 1) as $model) {
        $registry->register(model: $model, policy: app(DataLifecycleRegistry::class)->policyFor($model)::class);
    }
    expect(fn () => $registry->policyFor($models[0]))->toThrow(LogicException::class, 'Missing retention policy');
});

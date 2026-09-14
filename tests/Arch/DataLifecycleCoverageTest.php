<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\Lifecycle\RegistryImpl;

uses(DatabaseMigrations::class);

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

it('covers every current personal-data model with an erasure handler and a real subject carrier', function (): void {
    $registry = app(DataLifecycleRegistry::class);
    foreach (personalDataModels() as $model) {
        expect($registry->erasureFor($model))->toBeInstanceOf(ErasureHandler::class);
        $attribute = (new ReflectionClass($model))->getAttributes(PersonalData::class)[0]->newInstance();
        expect(Schema::hasColumn((new $model)->getTable(), $attribute->subject))->toBeTrue($model.' subject '.$attribute->subject);
    }
});

it('fails erasure coverage when a registration is removed or an AI model has no handler', function (): void {
    $registry = new RegistryImpl(container: app());
    expect(fn () => $registry->erasureFor(personalDataModels()[0]))->toThrow(LogicException::class, 'Missing erasure handler');
    expect(fn () => $registry->erasureFor(ErasureUnregisteredAiProfile::class))->toThrow(LogicException::class, 'Missing erasure handler');
});

#[PersonalData(subject: 'student_id')]
class ErasureUnregisteredAiProfile extends Model {}

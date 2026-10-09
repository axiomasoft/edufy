<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Infrastructure\Lifecycle\PersonalDataCatalog;
use Platform\Infrastructure\Lifecycle\RegistryImpl;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    PersonalDataCatalog::reset();
});

it('covers every current personal-data model with its registered retention policy', function (): void {
    $registry = app(DataLifecycleRegistry::class);
    $models = PersonalDataCatalog::models();
    expect(count($models))->toBeGreaterThanOrEqual(3);
    expect($models)->toContain(
        CntScript::class,
        CntModule::class,
        KbEntry::class,
        KbPretrainingCompletion::class,
    );
    foreach ($models as $model) {
        expect($registry->policyFor($model)->model())->toBe($model);
    }
});

it('fails coverage when any actual personal-data policy is removed', function (): void {
    $models = PersonalDataCatalog::models();
    $registry = new RegistryImpl(container: app());
    foreach (array_slice($models, 1) as $model) {
        $registry->register(model: $model, policy: app(DataLifecycleRegistry::class)->policyFor($model)::class);
    }
    expect(fn () => $registry->policyFor($models[0]))->toThrow(LogicException::class, 'Missing retention policy');
});

it('covers every current personal-data model with an erasure handler and a real subject carrier', function (): void {
    $registry = app(DataLifecycleRegistry::class);
    foreach (PersonalDataCatalog::models() as $model) {
        expect($registry->erasureFor($model))->toBeInstanceOf(ErasureHandler::class);
        assertPersonalDataSubjectCarrier($model);
    }
});

it('fails erasure coverage when a registration is removed or an AI model has no handler', function (): void {
    $registry = new RegistryImpl(container: app());
    expect(fn () => $registry->erasureFor(PersonalDataCatalog::models()[0]))->toThrow(LogicException::class, 'Missing erasure handler');
    expect(fn () => $registry->erasureFor(ErasureUnregisteredAiProfile::class))->toThrow(LogicException::class, 'Missing erasure handler');
});

it('fails when a personal-data subject is not a column and has no via resolver', function (): void {
    expect(fn () => assertPersonalDataSubjectCarrier(InvalidSubjectCarrier::class))
        ->toThrow(LogicException::class, 'subject definitely_not_a_column');
});

it('fails when a via resolver is not registered', function (): void {
    expect(fn () => assertPersonalDataSubjectCarrier(MissingViaResolverCarrier::class))
        ->toThrow(LogicException::class, 'Missing subject resolver not-registered');
});

function assertPersonalDataSubjectCarrier(string $model): void
{
    $attribute = (new ReflectionClass($model))->getAttributes(PersonalData::class)[0]->newInstance();
    if ($attribute->via !== null) {
        if (! app(PersonalDataSubjectResolvers::class)->has($attribute->via)) {
            throw new LogicException("Missing subject resolver {$attribute->via} for {$model}");
        }

        return;
    }

    $table = (new $model)->getTable();
    if (! Schema::hasColumn($table, $attribute->subject)) {
        throw new LogicException($model.' subject '.$attribute->subject.' is not a column');
    }
}

#[PersonalData(subject: 'student_id')]
class ErasureUnregisteredAiProfile extends Model {}

#[PersonalData(subject: 'definitely_not_a_column')]
class InvalidSubjectCarrier extends Model
{
    protected $table = 'users';
}

#[PersonalData(subject: 'author', via: 'not-registered')]
class MissingViaResolverCarrier extends Model
{
    protected $table = 'users';
}

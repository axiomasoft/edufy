<?php

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

uses(RefreshDatabase::class);

it('requires a scoped model for every physical root table carrying school_id', function (): void {
    $userLevelExceptions = [NotificationPreference::class];
    /** @var list<class-string<Model>> */
    $referenceSchoolIdExceptions = [
        GovMinistrySchoolStatsDaily::class,
        GovSchoolContingentSnapshot::class,
    ];
    $tables = DB::select(<<<'SQL'
        SELECT DISTINCT c.table_name
        FROM information_schema.columns c
        JOIN pg_class t ON t.relname = c.table_name
        JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = c.table_schema
        WHERE c.table_schema = 'public' AND c.column_name = 'school_id'
          AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = t.oid)
        SQL);
    $models = [];

    foreach (File::allFiles(base_path('Modules')) as $file) {
        if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/Domain/')) {
            continue;
        }

        $source = file_get_contents($file->getPathname());
        if (! is_string($source) || ! preg_match('/namespace\s+([^;]+);/', $source, $namespace)) {
            continue;
        }

        $class = $namespace[1].'\\'.$file->getBasename('.php');

        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $model = new $class;
        $models[$model->getTable()][] = $model;
    }

    expect($tables)->not->toBeEmpty();

    foreach ($tables as $table) {
        expect($models[$table->table_name] ?? [])->not->toBeEmpty("{$table->table_name}: нет модели");

        foreach ($models[$table->table_name] ?? [] as $model) {
            if (in_array($model::class, $referenceSchoolIdExceptions, true)) {
                $this->assertArrayNotHasKey(BelongsToSchoolScope::class, $model->getGlobalScopes(), $model::class.' must not treat school_id as tenancy');

                continue;
            }

            $this->assertArrayHasKey(BelongsToSchoolScope::class, $model->getGlobalScopes(), $model::class.' не применяет tenancy scope');
        }
    }

    foreach ($userLevelExceptions as $exception) {
        expect((new $exception)->getTable())->toBe('ntf_preferences');
        expect(Schema::hasColumn('ntf_preferences', 'school_id'))->toBeFalse();
    }
});

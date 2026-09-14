<?php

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
    $tables = DB::select(<<<'SQL'
        SELECT DISTINCT c.table_name
        FROM information_schema.columns c
        JOIN pg_class t ON t.relname = c.table_name
        JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = c.table_schema
        WHERE c.table_schema = 'public' AND c.column_name = 'school_id'
          AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = t.oid)
        SQL);
    $models = [];

    foreach (glob(base_path('Modules/*/src/Domain/Models')) as $directory) {
        $module = basename(dirname($directory, 3));

        foreach (File::allFiles($directory) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($directory) + 1, -4);
            $class = $module.'\\Domain\\Models\\'.str_replace('/', '\\', $relative);

            if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $model = new $class;
            $models[$model->getTable()][] = $model;
        }
    }

    expect($tables)->not->toBeEmpty();

    foreach ($tables as $table) {
        expect($models[$table->table_name] ?? [])->not->toBeEmpty("{$table->table_name}: нет модели");

        foreach ($models[$table->table_name] ?? [] as $model) {
            $this->assertArrayHasKey(BelongsToSchoolScope::class, $model->getGlobalScopes(), $model::class.' не применяет tenancy scope');
        }
    }

    foreach ($userLevelExceptions as $exception) {
        expect((new $exception)->getTable())->toBe('ntf_preferences');
        expect(Schema::hasColumn('ntf_preferences', 'school_id'))->toBeFalse();
    }
});

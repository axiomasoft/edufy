<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetValue;

return new class extends Migration
{
    public function up(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        DB::statement('CREATE SEQUENCE set_value_revisions START WITH 2');
        Schema::table((new SetDefinition)->getTable(), function (Blueprint $table): void {
            $table->jsonb('value_schema')->nullable(); // Existing module-defined keys migrate explicitly.
            $table->integer('schema_version')->default(1);
            $table->string('catalog_hash', 64)->nullable();
            $table->string('resolution', 10)->default('replace');
            $table->string('minimum_key', 80)->nullable();
            $table->foreign('minimum_key')->references('key')->on((new SetDefinition)->getTable())->restrictOnDelete();
        });
        Schema::table((new SetValue)->getTable(), function (Blueprint $table): void {
            $table->integer('schema_version')->default(1);
            $table->bigInteger('revision')->default(DB::raw("nextval('set_value_revisions')"));
        });
        DB::statement('ALTER SEQUENCE set_value_revisions OWNED BY set_values.revision');
        DB::statement("ALTER TABLE set_definitions ADD CONSTRAINT set_definition_contract CHECK (schema_version > 0 AND resolution IN ('replace', 'maximum') AND (resolution <> 'maximum' OR (value_type = 'int' AND minimum_key IS NULL)))");
        DB::statement('ALTER TABLE set_values ADD CONSTRAINT set_value_version CHECK (schema_version > 0 AND revision > 0)');
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        DB::statement('ALTER TABLE set_values DROP CONSTRAINT set_value_version');
        DB::statement('ALTER TABLE set_definitions DROP CONSTRAINT set_definition_contract');
        Schema::table((new SetValue)->getTable(), fn (Blueprint $table) => $table->dropColumn(['schema_version', 'revision']));
        Schema::table((new SetDefinition)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['minimum_key']);
            $table->dropColumn(['value_schema', 'schema_version', 'catalog_hash', 'resolution', 'minimum_key']);
        });
        DB::statement('DROP SEQUENCE IF EXISTS set_value_revisions');
    }
};

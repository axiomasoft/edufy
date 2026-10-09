<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::create('set_definitions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 80)->unique();
            $table->string('category', 30);
            $table->string('value_type', 10);
            $table->jsonb('default_value');
            $table->jsonb('constraints')->nullable();
            $table->jsonb('scope_levels');
            $table->text('description');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE set_definitions ADD CONSTRAINT set_definitions_value_type_check CHECK (value_type IN ('bool','enum','int','string','json','decimal'))");
        DB::statement("ALTER TABLE set_definitions ADD CONSTRAINT set_definitions_category_check CHECK (category IN ('ai','journal','messaging','social','privacy','schedule','billing','identity','moderation','notifications','attachments','showcase','audit','platform','clubs','content','gov','kb'))");
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('set_definitions');
    }
};

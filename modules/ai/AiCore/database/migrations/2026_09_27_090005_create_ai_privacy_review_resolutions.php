<?php

declare(strict_types=1);

use AiCore\Domain\Models\PrivacyReviewResolution;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        /** @var literal-string $tableName */
        $tableName = (new PrivacyReviewResolution)->getTable();
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->nullable()->index();
            $table->uuid('student_id')->index();
            $table->uuid('episode_id');
            $table->string('episode_kind', 20);
            $table->string('target_type', 60);
            $table->uuid('target_id');
            $table->uuid('actor_id');
            $table->string('actor_role');
            $table->string('decision', 30);
            $table->text('reason');
            $table->timestampTz('resolved_at');
            $table->unique(['episode_id', 'target_type', 'target_id'], 'ai__review_episode_target_unique');
        });
        DB::unprepared("CREATE OR REPLACE FUNCTION ai_privacy_review_resolutions_immutable() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Privacy resolutions are append-only'; END; $$;
            CREATE TRIGGER privacy_resolution_immutable BEFORE UPDATE OR DELETE ON {$tableName} FOR EACH ROW EXECUTE FUNCTION ai_privacy_review_resolutions_immutable();");
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists((new PrivacyReviewResolution)->getTable());
        DB::statement('DROP FUNCTION IF EXISTS ai_privacy_review_resolutions_immutable()');
    }
};

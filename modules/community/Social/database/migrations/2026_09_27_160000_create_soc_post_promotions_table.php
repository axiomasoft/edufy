<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Social\Domain\Models\PostPromotion;
use Social\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        $name = (new PostPromotion)->getTable();
        Schema::create($name, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id');
            $table->foreignUuid('author_user_id')->nullable();
            $table->string('source_post_ref', 40);
            $table->text('body')->nullable();
            $table->foreignUuid('about_student_id')->nullable()->index();
            $table->jsonb('depicted_student_ids')->nullable();
            $table->string('sockit_post_ref', 40)->nullable()->unique();
            $table->foreignUuid('confirmed_by')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();
            $table->index(['school_id', 'id']);
        });
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT soc_post_promotions_confirmation CHECK (sockit_post_ref IS NULL OR confirmed_at IS NOT NULL)");
        // The identity canonical-reference guard (K1: identity.idt_guard_canonical_reference on author_user_id,
        // about_student_id, confirmed_by) is a cross-schema trigger rebuilt by the canonical-reference migration.
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists((new PostPromotion)->getTable());
    }
};

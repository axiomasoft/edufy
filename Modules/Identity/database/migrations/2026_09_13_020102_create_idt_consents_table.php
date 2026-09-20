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
        Schema::create('idt_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('parent_id')->index();
            $table->uuid('student_id')->index();
            $table->uuid('school_id')->nullable()->index();
            $table->string('type', 50);
            $table->string('scope_type', 30)->nullable();
            $table->uuid('scope_id')->nullable();
            $table->string('policy_version', 20);
            $table->boolean('granted');
            $table->timestampTz('granted_at', precision: 6)->useCurrent();
            $table->ipAddress('ip')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('evidence_hash', 64)->nullable();
            $table->index(['student_id', 'type', 'granted_at', 'id']);
            $table->index(['student_id', 'type', 'scope_type', 'scope_id', 'granted_at', 'id']);
            $table->foreign('parent_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('school_id')->references('id')->on('org_schools')->nullOnDelete();
        });
        DB::statement('ALTER TABLE idt_consents ADD CONSTRAINT idt_consents_scope_sync CHECK ((scope_type IS NULL) = (scope_id IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_consents');
    }
};

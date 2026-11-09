<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idt_parent_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('parent_id')->index();
            $table->uuid('student_id')->index();
            $table->string('relation', 50)->default('parent');
            $table->boolean('consent_given')->default(false);
            $table->timestampTz('consent_at')->nullable();
            $table->ipAddress('consent_ip')->nullable();
            $table->boolean('is_primary')->default(true);
            $table->timestampsTz();
            $table->unique(['parent_id', 'student_id']);
            $table->foreign('parent_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_parent_links');
    }
};

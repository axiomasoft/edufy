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
        Schema::create('idt_school_staff', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('school_id')->index();
            $table->string('position', 100)->nullable();
            $table->date('hired_at')->nullable();
            $table->date('fired_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['user_id', 'school_id']);
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('school_id')->references('id')->on('org_schools')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE idt_school_staff ADD CONSTRAINT idt_school_staff_state_sync CHECK (is_active = (fired_at IS NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('idt_school_staff');
    }
};

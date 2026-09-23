<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idt_class_subjects', function (Blueprint $table): void {
            $table->foreign('scale_id')->references('id')->on('jrn_grade_scales')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('idt_class_subjects', function (Blueprint $table): void {
            $table->dropForeign(['scale_id']);
        });
    }
};

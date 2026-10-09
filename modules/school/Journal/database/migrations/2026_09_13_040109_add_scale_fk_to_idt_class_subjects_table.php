<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A4.2 (A4.1-3): the foreign key from SchoolOrg's idt_class_subjects.scale_id to Journal's jrn_grade_scales is
 * installed by Journal (owner of the referenced table, depends on SchoolOrg). Same service, same schema; name kept.
 */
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

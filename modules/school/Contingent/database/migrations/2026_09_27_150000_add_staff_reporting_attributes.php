<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $name = (new SchoolStaff)->getTable();
        Schema::table($name, function (Blueprint $table): void {
            $table->string('education_level', 40)->nullable();
            $table->string('qualification_category', 20)->nullable();
            $table->date('category_assigned_on')->nullable();
            $table->date('teaching_started_on')->nullable();
            $table->decimal('weekly_load_hours', 5, 2)->nullable();
        });
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT idt_school_staff_education_level_domain CHECK (education_level IS NULL OR education_level IN ('higher_pedagogical','higher_other','secondary_vocational_pedagogical','secondary_vocational_other','other')), ADD CONSTRAINT idt_school_staff_category_domain CHECK (qualification_category IS NULL OR qualification_category IN ('none','first','highest','correspondence')), ADD CONSTRAINT idt_school_staff_category_date CHECK (category_assigned_on IS NULL OR qualification_category IS NOT NULL), ADD CONSTRAINT idt_school_staff_load_nonnegative CHECK (weekly_load_hours IS NULL OR weekly_load_hours >= 0)");
    }

    public function down(): void
    {
        $name = (new SchoolStaff)->getTable();
        DB::statement("ALTER TABLE {$name} DROP CONSTRAINT idt_school_staff_education_level_domain, DROP CONSTRAINT idt_school_staff_category_domain, DROP CONSTRAINT idt_school_staff_category_date, DROP CONSTRAINT idt_school_staff_load_nonnegative");
        Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['education_level', 'qualification_category', 'category_assigned_on', 'teaching_started_on', 'weekly_load_hours']));
    }
};

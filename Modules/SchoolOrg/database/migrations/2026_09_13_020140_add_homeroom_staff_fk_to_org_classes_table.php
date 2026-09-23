<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_classes', function (Blueprint $table): void {
            $table->uuid('homeroom_staff_id')->nullable()->index();
            $table->foreign('homeroom_staff_id')->references('id')->on('idt_school_staff')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('org_classes', function (Blueprint $table): void {
            $table->dropForeign(['homeroom_staff_id']);
            $table->dropColumn('homeroom_staff_id');
        });
    }
};

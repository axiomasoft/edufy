<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idt_school_enrollments', function (Blueprint $table): void {
            $table->foreignUuid('entry_order_id')->nullable()->constrained(table: 'idt_enrollment_orders')->restrictOnDelete();
            $table->foreignUuid('exit_order_id')->nullable()->constrained(table: 'idt_enrollment_orders')->restrictOnDelete();
        });

        Schema::table('idt_student_transfers', function (Blueprint $table): void {
            $table->foreignUuid('exit_order_id')->nullable()->constrained(table: 'idt_enrollment_orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('idt_student_transfers', function (Blueprint $table): void {
            $table->dropForeign(['exit_order_id']);
            $table->dropColumn('exit_order_id');
        });

        Schema::table('idt_school_enrollments', function (Blueprint $table): void {
            $table->dropForeign(['entry_order_id']);
            $table->dropForeign(['exit_order_id']);
            $table->dropColumn(['entry_order_id', 'exit_order_id']);
        });
    }
};

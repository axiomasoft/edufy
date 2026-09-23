<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idt_student_transfers', function (Blueprint $table): void {
            $table->date('agreed_exit_date')->nullable();
            $table->string('resolution_note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('idt_student_transfers', fn (Blueprint $table) => $table->dropColumn(['agreed_exit_date', 'resolution_note']));
    }
};

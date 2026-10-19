<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jrn_submissions', function (Blueprint $table): void {
            $table->foreign('mark_id')->references('id')->on('jrn_marks')->restrictOnDelete();
        });
        Schema::table('jrn_marks', function (Blueprint $table): void {
            $table->foreign('submission_id')->references('id')->on('jrn_submissions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('jrn_marks', function (Blueprint $table): void {
            $table->dropForeign(['submission_id']);
        });
        Schema::table('jrn_submissions', function (Blueprint $table): void {
            $table->dropForeign(['mark_id']);
        });
    }
};

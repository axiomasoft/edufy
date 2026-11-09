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
            $table->jsonb('ai_check_intent')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('jrn_submissions', function (Blueprint $table): void {
            $table->dropColumn('ai_check_intent');
        });
    }
};

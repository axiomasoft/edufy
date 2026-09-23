<?php

declare(strict_types=1);

use Government\Domain\Models\Ministry;
use Government\Domain\Models\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new Region)->getTable(), function (Blueprint $table): void {
            $table->index('ministry_id');
            $table->foreign('ministry_id')->references('id')->on((new Ministry)->getTable())->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table((new Region)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['ministry_id']);
            $table->dropIndex(['ministry_id']);
        });
    }
};

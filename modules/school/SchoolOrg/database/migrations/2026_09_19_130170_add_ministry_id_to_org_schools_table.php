<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new School)->getTable(), function (Blueprint $table): void {
            $table->foreignUuid('ministry_id')->nullable()->index()->constrained(table: 'org_ministries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table((new School)->getTable(), function (Blueprint $table): void {
            $table->dropForeign(['ministry_id']);
            $table->dropColumn('ministry_id');
        });
    }
};

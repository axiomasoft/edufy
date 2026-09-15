<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Journal\Domain\Models\Assignment;
use SchoolOrg\Domain\Models\ClassSubject;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new Assignment)->getTable(), function (Blueprint $table): void {
            $table->foreignUuid('class_subject_id')
                ->nullable()
                ->constrained(table: (new ClassSubject)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table((new Assignment)->getTable(), function (Blueprint $table): void {
            $table->dropConstrainedForeignId('class_subject_id');
        });
    }
};

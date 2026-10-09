<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Showcase\Domain\Models\Site;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->unique()->constrained(table: 'org_schools')->restrictOnDelete();
            $table->string('slug', 60)->unique();
            $table->string('custom_domain')->nullable()->unique();
            $table->string('title');
            $table->string('theme', 30)->default('default');
            $table->jsonb('settings')->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Site)->getTable();
    }
};

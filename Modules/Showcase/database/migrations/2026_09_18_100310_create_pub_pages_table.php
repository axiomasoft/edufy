<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Showcase\Domain\Enums\PageStatus;
use Showcase\Domain\Models\Page;
use Showcase\Domain\Models\Site;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('site_id')->constrained(table: (new Site)->getTable())->restrictOnDelete();
            $table->string('slug', 80);
            $table->string('title');
            $table->jsonb('blocks');
            $table->string('status', 10)->default(PageStatus::Draft->value);
            $table->integer('sort_order')->default(0);
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->unique(['site_id', 'slug']);
        });

        $statuses = $this->enumValues(PageStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT pub_pages_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Page)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('author_profile_id')->constrained(table: (new MktAuthorProfile)->getTable())->restrictOnDelete();
            $table->uuid('course_id')->unique();
            $table->string('kind', 15);
            $table->decimal('price', total: 14, places: 2)->nullable();
            $table->char('currency', 3)->default('RUB');
            $table->decimal('commission_rate', total: 6, places: 4)->nullable();
            $table->string('status', 15)->default(MktListingStatus::Draft->value);
            $table->smallInteger('age_from')->nullable();
            $table->smallInteger('age_to')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'published_at'], 'mkt_listings_status_published_idx');
        });

        $statuses = $this->enumValues(MktListingStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_listings_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_listings_kind_domain CHECK (kind IN ('recorded','live','hybrid'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_listings_currency_rub CHECK (currency = 'RUB')");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_listings_age_range CHECK (age_to IS NULL OR age_from IS NULL OR age_to >= age_from)");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktListing)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

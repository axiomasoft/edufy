<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktLiveSession;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('listing_id')->constrained(table: (new MktListing)->getTable())->restrictOnDelete();
            $table->foreignUuid('author_profile_id')->constrained(table: (new MktAuthorProfile)->getTable())->restrictOnDelete();
            $table->string('title')->nullable();
            $table->timestampTz('starts_at');
            $table->string('timezone', 50);
            $table->smallInteger('duration_minutes')->nullable();
            $table->jsonb('external_meeting')->nullable();
            $table->foreignUuid('recording_file_id')->nullable()->constrained(table: 'att_files')->restrictOnDelete();
            $table->boolean('recording_required')->default(true);
            $table->string('status', 15)->default(MktLiveSessionStatus::Scheduled->value);
            $table->timestampsTz();
            $table->index(['listing_id', 'starts_at'], 'mkt_live_sessions_listing_starts_idx');
        });

        $statuses = $this->enumValues(MktLiveSessionStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_live_sessions_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktLiveSession)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

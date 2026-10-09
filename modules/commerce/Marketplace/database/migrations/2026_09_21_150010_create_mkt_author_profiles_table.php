<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained(table: 'users')->restrictOnDelete();
            $table->string('status', 20)->default(MktAuthorStatus::Draft->value);
            $table->string('display_name');
            $table->text('bio')->nullable();
            $table->jsonb('subjects')->nullable();
            $table->jsonb('verification')->nullable();
            $table->foreignUuid('verified_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampTz('verified_at')->nullable();
            $table->jsonb('payout_details')->nullable();
            $table->timestampsTz();
        });

        $statuses = $this->enumValues(MktAuthorStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_author_profiles_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktAuthorProfile)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};

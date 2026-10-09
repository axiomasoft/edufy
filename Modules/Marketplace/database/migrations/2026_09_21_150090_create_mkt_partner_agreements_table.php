<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktPartnerAgreement;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('author_profile_id')->constrained(table: (new MktAuthorProfile)->getTable())->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('content_hash', 64);
            $table->text('body');
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_to')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignUuid('accepted_by')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['author_profile_id', 'version'], 'mkt_partner_agreements_profile_version_uniq');
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mkt_partner_agreements_effective_range CHECK (effective_to IS NULL OR effective_to > effective_from)");
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktPartnerAgreement)->getTable();
    }
};

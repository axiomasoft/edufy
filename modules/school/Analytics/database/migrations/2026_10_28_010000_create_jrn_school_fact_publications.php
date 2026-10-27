<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jrn_school_fact_publications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->char('request_hash', 64);
            $table->jsonb('request');
            $table->jsonb('result_meta')->nullable();
            // Delivery progress is separate from the owner's completeness claim.
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->unique(['school_id', 'request_hash'], 'jrn_school_fact_publications_request');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // Refuse to discard durable replay progress once it contains data.
            DB::statement('ALTER TABLE jrn_school_fact_publications ADD CONSTRAINT jrn_school_fact_publications_rollback CHECK (false)');
            Schema::drop('jrn_school_fact_publications');
        });
    }
};

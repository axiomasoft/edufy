<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Live\Models\MktRecordingDestruction;
use Marketplace\Domain\Market\Models\MktLiveSession;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('live_session_id')->constrained(table: (new MktLiveSession)->getTable())->restrictOnDelete();
            $table->foreignUuid('recording_file_id')->constrained(table: 'att_files')->restrictOnDelete();
            $table->timestampTz('destroyed_at');
            $table->string('basis', 50);
            $table->jsonb('evidence')->nullable();
            $table->index(['live_session_id', 'destroyed_at'], 'mkt_recording_destructions_session_idx');
        });
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MktRecordingDestruction)->getTable();
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->foreignUuid('poll_id')->constrained(table: (new Poll)->getTable())->restrictOnDelete();
            $table->foreignUuid('voter_id')->constrained(table: 'users')->restrictOnDelete();
            $table->jsonb('option_ids');
            $table->timestampsTz();
            $table->primary(['poll_id', 'voter_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new PollVote)->getTable();
    }
};

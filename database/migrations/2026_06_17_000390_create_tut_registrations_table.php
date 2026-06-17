<?php

declare(strict_types=1);

use App\Models\Organization\Region;
use App\Models\Tutoring\TutoringRegistration;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('registrant_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('region_id')
                ->nullable()->index()
                ->constrained(table: (new Region)->getTable())->nullOnDelete();
            $table->string('status', 20)->default('active');
            // subscriptions — пакетная таблица (bigint id); без жёсткого FK, чтобы не связываться
            // с внутренней схемой subscriptionify.
            $table->foreignId('subscription_id')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new TutoringRegistration)->getTable();
    }
};

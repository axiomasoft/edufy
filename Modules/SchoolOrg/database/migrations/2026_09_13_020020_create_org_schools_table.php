<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->foreignUuid('type_id')->nullable()->index()->constrained(table: (new SchoolType)->getTable())->restrictOnDelete();
            $table->foreignUuid('network_id')->nullable()->index()->constrained(table: (new SchoolNetwork)->getTable())->nullOnDelete();
            $table->string('city', 100)->nullable();
            $table->text('address')->nullable();
            $table->string('inn', 12)->nullable()->unique();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('timezone', 50)->default('Europe/Moscow');
            $table->jsonb('settings')->nullable();
            $table->string('public_slug')->nullable()->unique();
            $table->string('plan', 50)->default('pilot');
            $table->boolean('is_active')->default(true);
            $table->timestampTz('onboarded_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new School)->getTable();
    }
};

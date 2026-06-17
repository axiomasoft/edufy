<?php

declare(strict_types=1);

use App\Models\Organization\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('country', 50);
            // FK на org_ministries добавляется отдельной ALTER-миграцией: ministries и regions
            // ссылаются друг на друга, поэтому одну сторону связи откладываем.
            $table->uuid('ministry_id')->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Region)->getTable();
    }
};

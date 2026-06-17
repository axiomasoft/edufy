<?php

declare(strict_types=1);

use App\Models\Identity\ParentLink;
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
            $table->foreignUuid('parent_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->string('relation', 50)->default('parent');
            // Денормализованный кеш согласия; источник истины — idt_consents.
            $table->boolean('consent_given')->default(false);
            $table->timestamp('consent_at')->nullable();
            $table->ipAddress('consent_ip')->nullable();
            $table->boolean('is_primary')->default(true);
            $table->timestamps();

            $table->unique(['parent_id', 'student_id'], 'idt_parent_links_parent_student_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ParentLink)->getTable();
    }
};

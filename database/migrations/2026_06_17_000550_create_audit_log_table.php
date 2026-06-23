<?php

declare(strict_types=1);

use App\Models\Audit\AuditLog;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Журнал значимых действий (ФЗ-152): согласия, erasure, кризисы, выдача ролей, биллинг.
 * Append-only, retention ≥3 года после удаления аккаунта — переживает right-to-erasure.
 * actor_id = NULL означает системное действие.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();

            $table->foreignUuid('actor_id')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();

            $table->string('action', 100)->index();
            $table->string('object_type', 50)->nullable();
            $table->uuid('object_id')->nullable();
            $table->jsonb('payload')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->timestamp('created_at')->useCurrent();

            // Выборка всей истории по конкретной сущности.
            $table->index(['object_type', 'object_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new AuditLog)->getTable();
    }
};

<?php

declare(strict_types=1);

use App\Models\Identity\Consent;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            $table->string('type', 50);
            $table->string('policy_version', 20);
            $table->boolean('granted');
            // Append-only: отзыв = новая строка (granted = false), не UPDATE.
            // precision=6 (микросекунды), иначе grant+revoke в одну секунду получают
            // одинаковый granted_at и «последняя» строка становится недетерминированной.
            $table->timestamp('granted_at', 6)->useCurrent();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->ipAddress('ip')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('evidence_hash', 64)->nullable();

            // Монотонный тайбрейкер «latest wins». PK — UUID, порядка вставки не задаёт,
            // а granted_at даже в микросекундах может совпасть при пакетной вставке. seq —
            // identity-столбец БД: строго возрастает на каждой строке. На него опираются
            // DISTINCT ON (index()) и чтение актуального согласия как вторичный ключ сортировки.
            $table->bigInteger('seq');

            $table->index(['student_id', 'type', 'granted_at', 'seq']);
        });

        // GENERATED ALWAYS AS IDENTITY — БД сама присваивает строго возрастающий seq;
        // делаем отдельным ALTER, чтобы не конфликтовать с uuid-первичным ключом id.
        DB::statement(
            "ALTER TABLE {$this->table()} ALTER COLUMN seq ADD GENERATED ALWAYS AS IDENTITY"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Consent)->getTable();
    }
};

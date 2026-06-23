<?php

declare(strict_types=1);

namespace App\Models\Identity;

use App\Enums\Identity\ConsentType;
use App\Models\User\User;
use Database\Factories\Identity\ConsentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Согласие на обработку ПД (ФЗ-152) — источник истины. Append-only: отзыв = новая строка с
 * granted = false, не UPDATE. evidence_hash — SHA256 текста формы, который видел родитель.
 * Хранится ≥ 3 года даже после удаления аккаунта (правовое основание обработки).
 */
#[Table(name: 'idt_consents')]
#[Fillable([
    'parent_id', 'student_id', 'type', 'policy_version', 'granted',
    'granted_at', 'revoked_at', 'ip', 'user_agent', 'evidence_hash',
])]
final class Consent extends Model
{
    /** @use HasFactory<ConsentFactory> */
    use HasFactory;

    use HasUuids;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ConsentType::class,
            'granted' => 'boolean',
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
            // seq назначает БД (GENERATED ALWAYS AS IDENTITY) — только читаем как тайбрейкер.
            'seq' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }
}

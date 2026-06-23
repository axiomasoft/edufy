<?php

declare(strict_types=1);

namespace App\Models\Audit;

use App\Models\User\User;
use Database\Factories\Audit\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Запись журнала значимых действий. Append-only (UPDATED_AT отключён), bigint-PK ради
 * дешёвой последовательной вставки. Переживает удаление аккаунта (retention ≥3 года).
 */
#[Table(name: 'audit_log')]
#[Fillable([
    'actor_id', 'action', 'object_type', 'object_id', 'payload', 'ip',
])]
final class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

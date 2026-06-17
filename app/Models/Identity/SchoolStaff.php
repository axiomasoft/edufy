<?php

declare(strict_types=1);

namespace App\Models\Identity;

use App\Models\Organization\School;
use App\Models\User\User;
use Database\Factories\Identity\SchoolStaffFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Сотрудник школы: связь user ↔ school с должностью и периодом работы. Уникальна по (user, school).
 * Полноценные роли/права — через AzGuard; здесь только доменная принадлежность к школе.
 */
#[Table(name: 'idt_school_staff')]
#[Fillable(['user_id', 'school_id', 'position', 'hired_at', 'fired_at', 'is_active'])]
final class SchoolStaff extends Model
{
    /** @use HasFactory<SchoolStaffFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hired_at' => 'date',
            'fired_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Models\Education;

use Database\Factories\Education\DisciplineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Учебный предмет в иерархическом глобальном справочнике (математика → алгебра → …).
 * Организующий центр для материалов, программ, карты знаний и прогресса. parent_id —
 * самоссылка для вложенности.
 */
#[Table(name: 'edu_disciplines')]
#[Fillable(['code', 'name', 'parent_id', 'grade_from', 'grade_to', 'is_active'])]
final class Discipline extends Model
{
    /** @use HasFactory<DisciplineFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'grade_from' => 'integer',
            'grade_to' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Родительская дисциплина (алгебра ⊂ математика).
     *
     * @return BelongsTo<Discipline, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Discipline, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Material, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }
}

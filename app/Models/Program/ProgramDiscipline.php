<?php

declare(strict_types=1);

namespace App\Models\Program;

use App\Models\Education\Discipline;
use Database\Factories\Program\ProgramDisciplineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Связка «дисциплина в программе» с учебной нагрузкой: сколько часов в неделю и обязательна ли.
 * Уникальна по паре (program_id, discipline_id).
 */
#[Table(name: 'prg_disciplines')]
#[Fillable(['program_id', 'discipline_id', 'hours_per_week', 'is_mandatory'])]
final class ProgramDiscipline extends Model
{
    /** @use HasFactory<ProgramDisciplineFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hours_per_week' => 'integer',
            'is_mandatory' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /**
     * @return HasMany<ProgramMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(ProgramMaterial::class);
    }
}

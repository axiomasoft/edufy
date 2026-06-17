<?php

declare(strict_types=1);

namespace App\Models\Program;

use App\Enums\Program\ProgramOverrideMode;
use App\Models\Education\Methodology;
use App\Models\Organization\Region;
use Database\Factories\Program\ProgramFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Региональная учебная программа. Не пересоздаётся с нуля: наследуется от родительской
 * (parent_program_id) через флаги inherit_* и режим override_mode (extend/replace), затем
 * поверх применяются явные правки из prg_overrides.
 */
#[Table(name: 'prg_programs')]
#[Fillable([
    'region_id', 'name', 'academic_year', 'grade_from', 'grade_to', 'default_methodology_id',
    'ministry_approved', 'approved_at', 'parent_program_id',
    'inherit_disciplines', 'inherit_materials', 'inherit_methodology', 'override_mode', 'is_active',
])]
final class Program extends Model
{
    /** @use HasFactory<ProgramFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'academic_year' => 'integer',
            'grade_from' => 'integer',
            'grade_to' => 'integer',
            'ministry_approved' => 'boolean',
            'approved_at' => 'datetime',
            'inherit_disciplines' => 'boolean',
            'inherit_materials' => 'boolean',
            'inherit_methodology' => 'boolean',
            'override_mode' => ProgramOverrideMode::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * Методика по умолчанию для программы.
     *
     * @return BelongsTo<Methodology, $this>
     */
    public function defaultMethodology(): BelongsTo
    {
        return $this->belongsTo(Methodology::class, 'default_methodology_id');
    }

    /**
     * Программа, от которой наследуется текущая.
     *
     * @return BelongsTo<Program, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_program_id');
    }

    /**
     * @return HasMany<Program, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_program_id');
    }

    /**
     * @return HasMany<ProgramDiscipline, $this>
     */
    public function disciplines(): HasMany
    {
        return $this->hasMany(ProgramDiscipline::class);
    }

    /**
     * @return HasMany<ProgramOverride, $this>
     */
    public function overrides(): HasMany
    {
        return $this->hasMany(ProgramOverride::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Models\Program;

use App\Enums\Program\ProgramMaterialOverrideScope;
use App\Models\Education\Material;
use Database\Factories\Program\ProgramMaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Материал, рекомендованный для дисциплины внутри программы. is_primary отделяет основной
 * учебник от дополнительных; override_scope фиксирует уровень переопределения видимости.
 */
#[Table(name: 'prg_materials')]
#[Fillable(['program_discipline_id', 'material_id', 'is_primary', 'override_scope'])]
final class ProgramMaterial extends Model
{
    /** @use HasFactory<ProgramMaterialFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'override_scope' => ProgramMaterialOverrideScope::class,
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ProgramDiscipline, $this>
     */
    public function programDiscipline(): BelongsTo
    {
        return $this->belongsTo(ProgramDiscipline::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}

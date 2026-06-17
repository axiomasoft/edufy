<?php

declare(strict_types=1);

namespace App\Models\Program;

use App\Enums\Program\OverrideAction;
use App\Enums\Program\OverrideEntityType;
use Database\Factories\Program\ProgramOverrideFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Явное переопределение наследования в региональной программе: добавить/отключить/заменить
 * дисциплину, материал или методику. entity_id и replacement_entity_id — полиморфные ссылки,
 * различаемые по entity_type, поэтому без жёсткого FK.
 */
#[Table(name: 'prg_overrides')]
#[Fillable(['program_id', 'entity_type', 'entity_id', 'override_action', 'replacement_entity_id', 'comment'])]
final class ProgramOverride extends Model
{
    /** @use HasFactory<ProgramOverrideFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entity_type' => OverrideEntityType::class,
            'override_action' => OverrideAction::class,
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
}

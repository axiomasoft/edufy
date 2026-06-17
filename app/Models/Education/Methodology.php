<?php

declare(strict_types=1);

namespace App\Models\Education;

use App\Enums\Education\MethodologyScope;
use App\Models\Organization\Ministry;
use App\Models\Organization\School;
use Database\Factories\Education\MethodologyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Педагогическая методика (Выготский, Макаренко, сократический диалог, ФГОС-2025, кастомные).
 * Не UI-тема, а ядро поведения ИИ-репетитора: стиль объяснений, подача подсказок, темп, реакция.
 * Может принадлежать министерству или конкретной школе в зависимости от scope.
 */
#[Table(name: 'edu_methodologies')]
#[Fillable(['code', 'name', 'description', 'author', 'scope', 'ministry_id', 'school_id', 'is_active'])]
final class Methodology extends Model
{
    /** @use HasFactory<MethodologyFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope' => MethodologyScope::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Ministry, $this>
     */
    public function ministry(): BelongsTo
    {
        return $this->belongsTo(Ministry::class);
    }

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}

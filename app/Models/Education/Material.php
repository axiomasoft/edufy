<?php

declare(strict_types=1);

namespace App\Models\Education;

use App\Enums\Education\MaterialScope;
use App\Enums\Education\MaterialType;
use App\Models\Library\DigitalTextbook;
use App\Models\Organization\Ministry;
use App\Models\Organization\Region;
use App\Models\Organization\School;
use Database\Factories\Education\MaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Учебный материал в глобальном каталоге (учебник, тетрадь, курс, сборник задач). Это
 * переиспользуемый справочный объект: создаётся один раз и применяется в регионах, школах,
 * репетиторстве. Оцифрованная версия хранится в lib_textbooks (digital_textbook_id).
 */
#[Table(name: 'edu_materials')]
#[Fillable([
    'discipline_id', 'type', 'title', 'author', 'publisher', 'edition_year', 'grade',
    'scope', 'ministry_id', 'region_id', 'school_id', 'is_digitized', 'digital_textbook_id', 'is_active',
])]
final class Material extends Model
{
    /** @use HasFactory<MaterialFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MaterialType::class,
            'scope' => MaterialScope::class,
            'edition_year' => 'integer',
            'grade' => 'integer',
            'is_digitized' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }

    /**
     * @return BelongsTo<Ministry, $this>
     */
    public function ministry(): BelongsTo
    {
        return $this->belongsTo(Ministry::class);
    }

    /**
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /**
     * Оцифрованная версия материала.
     *
     * @return BelongsTo<DigitalTextbook, $this>
     */
    public function digitalTextbook(): BelongsTo
    {
        return $this->belongsTo(DigitalTextbook::class);
    }
}

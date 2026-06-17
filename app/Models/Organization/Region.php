<?php

declare(strict_types=1);

namespace App\Models\Organization;

use Database\Factories\Organization\RegionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Территориальная единица (субъект федерации / административный регион). Регион может
 * переопределять федеральную программу и привязан к своему органу управления образованием.
 */
#[Table(name: 'org_regions')]
#[Fillable(['code', 'name', 'country', 'ministry_id', 'is_active'])]
final class Region extends Model
{
    /** @use HasFactory<RegionFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Региональный орган управления образованием.
     *
     * @return BelongsTo<Ministry, $this>
     */
    public function ministry(): BelongsTo
    {
        return $this->belongsTo(Ministry::class);
    }

    /**
     * @return HasMany<School, $this>
     */
    public function schools(): HasMany
    {
        return $this->hasMany(School::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Models\Organization;

use Database\Factories\Organization\MinistryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Министерство / орган управления образованием (B2G-направление). Может быть привязано
 * к региону; на старте заполняется одной записью-заглушкой федерального уровня.
 */
#[Table(name: 'org_ministries')]
#[Fillable(['name', 'region_id', 'code', 'is_active'])]
final class Ministry extends Model
{
    /** @use HasFactory<MinistryFactory> */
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
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * @return HasMany<School, $this>
     */
    public function schools(): HasMany
    {
        return $this->hasMany(School::class);
    }
}

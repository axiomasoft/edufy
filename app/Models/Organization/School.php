<?php

declare(strict_types=1);

namespace App\Models\Organization;

use App\Enums\Organization\SchoolPlan;
use App\Enums\Organization\SchoolType;
use App\Models\Program\Program;
use Database\Factories\Organization\SchoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Учебное заведение: государственная/частная школа, центр, онлайн-школа или репетиторский
 * центр. Привязана к региону и применяемой региональной программе; ИНН нужен для B2B-контрактов.
 */
#[Table(name: 'org_schools')]
#[Fillable([
    'ministry_id', 'region_id', 'program_id', 'name', 'type', 'city', 'address',
    'inn', 'contact_email', 'contact_phone', 'plan', 'is_active', 'onboarded_at',
])]
final class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SchoolType::class,
            'plan' => SchoolPlan::class,
            'is_active' => 'boolean',
            'onboarded_at' => 'datetime',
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
     * @return BelongsTo<Region, $this>
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * Применяемая региональная программа.
     *
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * @return HasMany<SchoolClass, $this>
     */
    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }
}

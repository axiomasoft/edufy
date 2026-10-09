<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Government\Database\Factories\MinistryFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $name
 * @property string|null $region_id
 * @property string|null $code
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'org_ministries')]
final class Ministry extends Model
{
    /** @use HasFactory<MinistryFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(related: Region::class);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function newFactory(): MinistryFactory
    {
        return MinistryFactory::new();
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\VidAssetFactory;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $module_id
 * @property string|null $scene_id
 * @property VidAssetType $asset_type
 * @property string $storage_ref
 * @property int|null $duration_seconds
 * @property string|null $mime_type
 * @property string $generation_job_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'vid_assets')]
final class VidAsset extends Model
{
    /** @use HasFactory<VidAssetFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['asset_type' => VidAssetType::class];
    }

    /** @return BelongsTo<VidGenerationJob, $this> */
    public function generationJob(): BelongsTo
    {
        return $this->belongsTo(VidGenerationJob::class, 'generation_job_id');
    }

    protected static function newFactory(): VidAssetFactory
    {
        return VidAssetFactory::new();
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\VidGenerationJobFactory;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $module_id
 * @property string|null $scene_id
 * @property VidJobType $job_type
 * @property string $provider_adapter
 * @property VidJobStatus $status
 * @property int $attempt
 * @property string $ai_task_id
 * @property string|null $output_asset_id
 * @property string|null $error
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'vid_generation_jobs')]
final class VidGenerationJob extends Model
{
    /** @use HasFactory<VidGenerationJobFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'job_type' => VidJobType::class,
            'status' => VidJobStatus::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<CntModule, $this>
     */
    public function module(): BelongsTo
    {
        return $this->belongsTo(CntModule::class, 'module_id');
    }

    protected static function newFactory(): VidGenerationJobFactory
    {
        return VidGenerationJobFactory::new();
    }
}

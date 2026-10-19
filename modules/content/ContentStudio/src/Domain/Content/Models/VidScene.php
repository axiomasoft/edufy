<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\VidSceneFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $storyboard_id
 * @property int $sequence
 * @property string $description
 * @property int|null $duration_seconds
 * @property string|null $reference_image_ref
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'vid_scenes')]
final class VidScene extends Model
{
    /** @use HasFactory<VidSceneFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    /** @return BelongsTo<VidStoryboard, $this> */
    public function storyboard(): BelongsTo
    {
        return $this->belongsTo(VidStoryboard::class, 'storyboard_id');
    }

    protected static function newFactory(): VidSceneFactory
    {
        return VidSceneFactory::new();
    }
}

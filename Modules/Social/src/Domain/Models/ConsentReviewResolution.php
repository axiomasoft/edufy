<?php

declare(strict_types=1);

namespace Social\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $episode_id
 * @property string $target_id
 * @property string $decision
 * @property string $reason
 */
#[Table(name: 'soc_consent_review_resolutions', timestamps: false)]
final class ConsentReviewResolution extends Model
{
    use BelongsToSchool, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['resolved_at' => 'immutable_datetime'];
    }
}

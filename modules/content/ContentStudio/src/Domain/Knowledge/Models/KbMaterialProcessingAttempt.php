<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $source_id
 * @property int $source_revision
 * @property string $original_id
 * @property string $rights_revision_id
 * @property int $rights_revision
 * @property string $action
 * @property string $purpose
 * @property string $region
 * @property string|null $provider_residency
 * @property string $actor_id
 * @property string $input_hash
 * @property string $status
 * @property string|null $result_ref
 * @property string|null $withheld_reason
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $resolved_at
 */
#[Table(name: 'kb_material_processing_attempts')]
final class KbMaterialProcessingAttempt extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'source_revision' => 'integer',
            'rights_revision' => 'integer',
            'started_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\RetentionPartitionStepFactory;

/**
 * @property string $partition_name
 * @property string $parent_table
 * @property int $relation_oid
 * @property string $status
 * @property CarbonImmutable $lower_bound
 * @property CarbonImmutable $upper_bound
 */
#[Table(name: 'retention_partition_steps')]
final class RetentionPartitionStep extends Model
{
    /** @use HasFactory<RetentionPartitionStepFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function newFactory(): RetentionPartitionStepFactory
    {
        return RetentionPartitionStepFactory::new();
    }

    protected function casts(): array
    {
        return ['lower_bound' => 'immutable_datetime', 'upper_bound' => 'immutable_datetime', 'relation_oid' => 'integer'];
    }
}

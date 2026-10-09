<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\MarkDisputeFactory;
use Journal\Domain\Enums\MarkDisputeStatus;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $mark_id
 * @property string $raised_by
 * @property string $reason
 * @property MarkDisputeStatus $status
 * @property string|null $resolved_by
 * @property string|null $resolution
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'raised_by')]
#[Table(name: 'jrn_mark_disputes')]
final class MarkDispute extends Model
{
    /** @use HasFactory<MarkDisputeFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['resolved_at' => 'immutable_datetime', 'status' => MarkDisputeStatus::class];
    }

    protected static function newFactory(): MarkDisputeFactory
    {
        return MarkDisputeFactory::new();
    }
}

<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * C2.2: one run of a Government projection (the persisted intent). `building` resumes from its checkpoint after a kill
 * and is invisible to readers; completion and the publication head advance together. At most one daily generation builds.
 *
 * @property string $id
 * @property string $kind
 * @property string $status pending|building|complete|abandoned
 * @property string|null $annual_request_key
 * @property string|null $request_key
 * @property CarbonImmutable $window_from
 * @property CarbonImmutable $window_to
 * @property CarbonImmutable $high_water_mark
 * @property array<string, mixed>|null $checkpoint
 * @property list<string>|null $school_ids_snapshot
 * @property array<string, string>|null $annual_jurisdictions_snapshot
 * @property int $attempts
 * @property string|null $lease_token
 * @property CarbonImmutable|null $lease_expires_at
 * @property string|null $last_error
 * @property CarbonImmutable|null $completed_at
 * @property string|null $publication_mode
 * @property string|null $base_generation_id
 * @property string|null $scope_school_id
 * @property CarbonImmutable|null $published_at
 */
#[Table(name: 'gov_projection_generations')]
final class GovProjectionGeneration extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'window_from' => 'immutable_date:Y-m-d',
            'window_to' => 'immutable_date:Y-m-d',
            'high_water_mark' => 'immutable_datetime',
            'checkpoint' => 'array',
            'school_ids_snapshot' => 'array',
            'annual_jurisdictions_snapshot' => 'array',
            'attempts' => 'integer',
            'lease_expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }
}

<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $caller_service
 * @property string $command_id
 * @property string $operation
 * @property string $actor_id
 * @property string|null $school_id
 * @property string $input_hash
 * @property array<string, mixed> $target_tuple
 * @property string $status
 * @property string|null $decision_id
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'mod_held_review_admissions')]
final class HeldReviewAdmission extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'target_tuple' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }
}

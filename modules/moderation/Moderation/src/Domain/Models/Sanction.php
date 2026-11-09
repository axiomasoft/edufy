<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Moderation\Database\Factories\SanctionFactory;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string $user_id
 * @property SanctionKind $kind
 * @property string|null $scope_type
 * @property string|null $scope_id
 * @property string $issued_by
 * @property string|null $report_id
 * @property string $reason
 * @property SanctionStatus $status
 * @property int $revision
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'mod_sanctions')]
final class Sanction extends Model
{
    /** @use HasFactory<SanctionFactory> */
    use BelongsToTenant, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'kind' => SanctionKind::class,
            'status' => SanctionStatus::class,
            'revision' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): SanctionFactory
    {
        return SanctionFactory::new();
    }
}

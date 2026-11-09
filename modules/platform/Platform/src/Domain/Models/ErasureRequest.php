<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Database\Factories\ErasureRequestFactory;
use Platform\Domain\Erasure\ErasureStatus;

/**
 * @property string $id
 * @property string $subject_user_id
 * @property string $requested_by
 * @property string|null $school_id
 * @property string $purpose
 * @property array<string, mixed> $scope
 * @property list<string> $required_owners
 * @property int $version
 * @property ErasureStatus $status
 * @property array<string,array{action:string,counts:array<string,int>,retention_basis:?string}> $reports
 * @property CarbonImmutable $sla_due_at
 * @property CarbonImmutable|null $completed_at
 */
#[PersonalData(subject: 'subject_user_id')]
#[Table(name: 'erasure_requests')]
final class ErasureRequest extends Model
{
    /** @use HasFactory<ErasureRequestFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $guarded = ['status', 'reports', 'completed_at', 'rejection_reason'];

    protected function casts(): array
    {
        return [
            'status' => ErasureStatus::class,
            'reports' => 'array',
            'scope' => 'array',
            'required_owners' => 'array',
            'version' => 'integer',
            'requested_at' => 'immutable_datetime',
            'sla_due_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ErasureRequestFactory
    {
        return ErasureRequestFactory::new();
    }
}

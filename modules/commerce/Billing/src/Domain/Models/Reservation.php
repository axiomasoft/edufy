<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * one credit reservation of a caller service operation (commerce.reservations.*). UNIQUE(caller, operation_id):
 * a retry with the same request_hash returns the same reservation; a different body is a conflict. State is durable and
 * explicit (reserved → captured | released | expired); capture/release have exactly one winner.
 *
 * @property string $id
 * @property string $state
 * @property CarbonImmutable $lease_until
 */
#[Table(name: 'bil_reservations')]
final class Reservation extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'captured_minor' => 'integer',
            'lease_until' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
        ];
    }
}

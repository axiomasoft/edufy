<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Contracts\BalanceCheckpointData;
use Billing\Database\Factories\BalanceCheckpointFactory;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $account_id
 * @property int $last_seq
 * @property string|null $last_entry_id
 * @property string $snapshot_balance
 * @property \Illuminate\Support\Carbon $as_of
 */
#[Table(name: 'bil_balance_checkpoints')]
final class BalanceCheckpoint extends Model
{
    /** @use HasFactory<BalanceCheckpointFactory> */
    use HasFactory, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'snapshot_balance' => 'decimal:4',
            'last_seq' => 'integer',
            'as_of' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): BalanceCheckpointFactory
    {
        return BalanceCheckpointFactory::new();
    }

    public function toData(): BalanceCheckpointData
    {
        $asOf = $this->as_of;
        $immutable = $asOf instanceof DateTimeImmutable
            ? $asOf
            : DateTimeImmutable::createFromInterface($asOf);

        return new BalanceCheckpointData(
            id: (string) $this->id,
            accountId: (string) $this->account_id,
            lastSeq: (int) $this->last_seq,
            lastEntryId: $this->last_entry_id !== null ? (string) $this->last_entry_id : null,
            snapshotBalance: (string) $this->snapshot_balance,
            asOf: $immutable,
        );
    }
}

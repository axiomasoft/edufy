<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditEntryType;
use Billing\Database\Factories\CreditEntryFactory;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $account_id
 * @property string|null $prev_entry_id
 * @property int $seq
 * @property string $delta
 * @property string $balance_after
 * @property CreditEntryType $entry_type
 * @property Carbon $created_at
 */
#[Table(name: 'bil_credit_entries')]
final class CreditEntry extends Model
{
    /** @use HasFactory<CreditEntryFactory> */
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
            'entry_type' => CreditEntryType::class,
            'seq' => 'integer',
            'delta' => 'decimal:4',
            'balance_after' => 'decimal:4',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): CreditEntryFactory
    {
        return CreditEntryFactory::new();
    }

    public function toData(): CreditEntryData
    {
        $createdAt = $this->created_at;
        $immutable = $createdAt instanceof \DateTimeImmutable
            ? $createdAt
            : DateTimeImmutable::createFromInterface($createdAt);

        return new CreditEntryData(
            id: (string) $this->id,
            accountId: (string) $this->account_id,
            prevEntryId: $this->prev_entry_id !== null ? (string) $this->prev_entry_id : null,
            seq: (int) $this->seq,
            delta: (string) $this->delta,
            balanceAfter: (string) $this->balance_after,
            entryType: $this->entry_type,
            createdAt: $immutable,
        );
    }
}

<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marketplace\Database\Factories\MktAuthorLedgerEntryFactory;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;

/**
 * Платформенный контур маркетплейса: колонки `school_id` нет по конструкции (инв. 97).
 * Модель намеренно вне глобального tenancy-скоупа `BelongsToSchool`.
 *
 * @property string $id
 * @property string $author_profile_id
 * @property string $currency
 * @property string|null $prev_entry_id
 * @property string $delta
 * @property string $balance_after
 * @property MktLedgerEntryType $entry_type
 * @property string|null $purchase_id
 * @property string|null $payout_reference_key
 * @property array<string, mixed>|null $payout_reference
 * @property string|null $comment
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'mkt_author_ledger')]
final class MktAuthorLedgerEntry extends Model
{
    /** @use HasFactory<MktAuthorLedgerEntryFactory> */
    use HasFactory, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'entry_type' => MktLedgerEntryType::class,
            'delta' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'payout_reference' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MktAuthorProfile, $this> */
    public function authorProfile(): BelongsTo
    {
        return $this->belongsTo(related: MktAuthorProfile::class, foreignKey: 'author_profile_id');
    }

    /** @return BelongsTo<MktPurchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(related: MktPurchase::class, foreignKey: 'purchase_id');
    }

    /** @return BelongsTo<MktAuthorLedgerEntry, $this> */
    public function previousEntry(): BelongsTo
    {
        return $this->belongsTo(related: self::class, foreignKey: 'prev_entry_id');
    }

    protected static function newFactory(): MktAuthorLedgerEntryFactory
    {
        return MktAuthorLedgerEntryFactory::new();
    }
}

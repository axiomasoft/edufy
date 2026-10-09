<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Billing\Domain\Models\Payment;
use Carbon\CarbonImmutable;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marketplace\Database\Factories\MktPurchaseFactory;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * Платформенный контур маркетплейса: колонки `school_id` нет по конструкции (инв. 97).
 * Модель намеренно вне глобального tenancy-скоупа `BelongsToSchool`.
 *
 * @property string $id
 * @property string $listing_id
 * @property string $buyer_id
 * @property string $student_id
 * @property string|null $payment_id
 * @property string $amount
 * @property string $currency
 * @property string $commission_rate
 * @property string $commission_amount
 * @property string $author_amount
 * @property string|null $sale_channel
 * @property MktPurchaseStatus $status
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'mkt_purchases')]
final class MktPurchase extends Model
{
    /** @use HasFactory<MktPurchaseFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MktPurchaseStatus::class,
            'amount' => 'decimal:2',
            'commission_rate' => 'decimal:4',
            'commission_amount' => 'decimal:2',
            'author_amount' => 'decimal:2',
            'paid_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MktListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(related: MktListing::class, foreignKey: 'listing_id');
    }

    /** @return BelongsTo<User, $this> */
    public function buyer(): BelongsTo
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.models.mktpurchase.buyer');
        return $this->belongsTo(related: User::class, foreignKey: 'buyer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function student(): BelongsTo
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.models.mktpurchase.student');
        return $this->belongsTo(related: User::class, foreignKey: 'student_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(related: Payment::class, foreignKey: 'payment_id');
    }

    protected static function newFactory(): MktPurchaseFactory
    {
        return MktPurchaseFactory::new();
    }
}

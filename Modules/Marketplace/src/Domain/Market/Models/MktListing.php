<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Marketplace\Database\Factories\MktListingFactory;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * Платформенный контур маркетплейса: колонки `school_id` нет по конструкции (инв. 97).
 * Модель намеренно вне глобального tenancy-скоупа `BelongsToSchool`.
 *
 * @property string $id
 * @property string $author_profile_id
 * @property string $course_id
 * @property string $kind
 * @property string|null $price
 * @property string $currency
 * @property string|null $commission_rate
 * @property MktListingStatus $status
 * @property int|null $age_from
 * @property int|null $age_to
 * @property bool $operator_not_executor
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'mkt_listings')]
final class MktListing extends Model
{
    /** @use HasFactory<MktListingFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MktListingStatus::class,
            'price' => 'decimal:2',
            'commission_rate' => 'decimal:4',
            'published_at' => 'immutable_datetime',
            'operator_not_executor' => 'boolean',
        ];
    }

    /** @return BelongsTo<MktAuthorProfile, $this> */
    public function authorProfile(): BelongsTo
    {
        return $this->belongsTo(related: MktAuthorProfile::class, foreignKey: 'author_profile_id');
    }

    /** @return HasMany<MktSubmission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(related: MktSubmission::class, foreignKey: 'listing_id');
    }

    protected static function newFactory(): MktListingFactory
    {
        return MktListingFactory::new();
    }
}

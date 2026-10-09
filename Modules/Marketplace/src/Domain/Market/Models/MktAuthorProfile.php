<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Marketplace\Database\Factories\MktAuthorProfileFactory;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktAuthorTaxStatus;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * Платформенный контур маркетплейса: колонки `school_id` нет по конструкции (инв. 97).
 * Модель намеренно вне глобального tenancy-скоупа `BelongsToSchool`.
 *
 * @property string $id
 * @property string $user_id
 * @property MktAuthorStatus $status
 * @property string $display_name
 * @property string|null $bio
 * @property array<string, mixed>|null $subjects
 * @property array<string, mixed>|null $verification
 * @property string|null $verified_by
 * @property CarbonImmutable|null $verified_at
 * @property array<string, mixed>|null $payout_details
 * @property MktAuthorTaxStatus|null $tax_status
 * @property CarbonImmutable|null $tax_status_verified_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'mkt_author_profiles')]
final class MktAuthorProfile extends Model
{
    /** @use HasFactory<MktAuthorProfileFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MktAuthorStatus::class,
            'subjects' => 'array',
            'verification' => 'array',
            'payout_details' => 'array',
            'verified_at' => 'immutable_datetime',
            'tax_status' => MktAuthorTaxStatus::class,
            'tax_status_verified_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.models.mktauthorprofile.user');
        return $this->belongsTo(related: User::class);
    }

    /** @return HasMany<MktListing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(related: MktListing::class, foreignKey: 'author_profile_id');
    }

    protected static function newFactory(): MktAuthorProfileFactory
    {
        return MktAuthorProfileFactory::new();
    }
}

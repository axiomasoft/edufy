<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\LegalEntityStatus;
use Billing\Domain\Enums\TaxRegime;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Table(name: 'bil_legal_entities')]
final class LegalEntity extends Model
{
    use HasUuids;

    public const REQUISITES = [
        'entity_kind', 'legal_name', 'short_name', 'inn', 'kpp', 'ogrn', 'legal_address', 'postal_address',
        'signatory_name', 'signatory_title', 'signatory_basis', 'tax_regime', 'edu_license_number', 'edu_license_issued_at',
    ];

    protected $fillable = self::REQUISITES;

    protected function casts(): array
    {
        return [
            'owner_type' => LegalEntityOwnerType::class,
            'entity_kind' => LegalEntityKind::class,
            'tax_regime' => TaxRegime::class,
            'status' => LegalEntityStatus::class,
            'verified_at' => 'immutable_datetime',
            'edu_license_issued_at' => 'immutable_date',
            'version' => 'integer',
        ];
    }

    /** @return Builder<self> */
    public static function activeOwner(LegalEntityOwnerType $ownerType, string $ownerId): Builder
    {
        return self::query()->where('owner_type', $ownerType->value)->where('owner_id', $ownerId)
            ->whereIn('status', LegalEntityStatus::activeValues());
    }

    /** @return HasOne<BillingProfile, $this> */
    public function activeProfile(): HasOne
    {
        return $this->hasOne(BillingProfile::class)->whereNull('archived_at')->where('is_default', true);
    }
}

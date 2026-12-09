<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Database\Factories\SchoolFactory;
use SchoolOrg\Domain\Enums\SchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind;

/**
 * @property string $id
 * @property string $name
 * @property string|null $type_id
 * @property string|null $network_id
 * @property string|null $country_id
 * @property string|null $region_id
 * @property string|null $ministry_id
 * @property string|null $city
 * @property string|null $address
 * @property string|null $inn
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string $timezone
 * @property array<string, mixed>|null $settings
 * @property string|null $public_slug
 * @property string $plan
 * @property bool $is_active
 * @property CarbonImmutable|null $onboarded_at
 * @property string $billing_classification_status
 * @property SchoolOwnershipKind|null $ownership_kind
 * @property SchoolBillingMode|null $billing_mode
 * @property int $billing_profile_revision
 * @property CarbonImmutable|null $billing_profile_classified_at
 */
#[Table(name: 'org_schools')]
final class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'is_active' => 'boolean',
            'onboarded_at' => 'immutable_datetime',
            'billing_classification_status' => 'string',
            'ownership_kind' => SchoolOwnershipKind::class,
            'billing_mode' => SchoolBillingMode::class,
            'billing_profile_revision' => 'integer',
            'billing_profile_classified_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): SchoolFactory
    {
        return SchoolFactory::new();
    }
}

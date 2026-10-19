<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Database\Factories\EntitlementFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $account_id
 * @property string $feature_code
 * @property bool $enabled
 * @property string|null $value
 * @property string|null $reset_interval
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'bil_entitlements')]
final class Entitlement extends Model
{
    /** @use HasFactory<EntitlementFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'value' => 'decimal:4',
        ];
    }

    protected static function newFactory(): EntitlementFactory
    {
        return EntitlementFactory::new();
    }
}

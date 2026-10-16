<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Database\Factories\CreditAccountFactory;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $holder_type
 * @property string $holder_id
 * @property numeric-string $balance
 * @property numeric-string|null $low_balance_threshold
 * @property array<string, mixed>|null $auto_topup
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'holder_id')]
#[Table(name: 'bil_credit_accounts')]
final class CreditAccount extends Model
{
    public const array SCHOOL_HOLDER_TYPES = ['org_schools', 'SchoolOrg\\Domain\\Models\\School'];

    /** @use HasFactory<CreditAccountFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:4',
            'low_balance_threshold' => 'decimal:4',
            'auto_topup' => 'array',
        ];
    }

    protected static function newFactory(): CreditAccountFactory
    {
        return CreditAccountFactory::new();
    }
}

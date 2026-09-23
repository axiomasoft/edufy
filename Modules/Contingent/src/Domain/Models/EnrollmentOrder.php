<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\EnrollmentOrderFactory;
use Contingent\Domain\Enums\EnrollmentOrderType;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $order_no
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable|null $effective_on
 * @property EnrollmentOrderType $order_type
 * @property string|null $subject_summary
 * @property string|null $signed_by
 * @property string|null $signer_position
 * @property string|null $basis_ref
 * @property bool $is_external
 * @property string|null $external_issuer
 * @property string|null $file_id
 * @property string|null $signature_ref
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'idt_enrollment_orders')]
final class EnrollmentOrder extends Model
{
    /** @use HasFactory<EnrollmentOrderFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'effective_on' => 'immutable_date', 'is_external' => 'boolean', 'order_type' => EnrollmentOrderType::class];
    }

    protected static function newFactory(): EnrollmentOrderFactory
    {
        return EnrollmentOrderFactory::new();
    }
}

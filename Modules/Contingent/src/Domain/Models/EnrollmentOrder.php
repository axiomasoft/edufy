<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\EnrollmentOrderFactory;
use Contingent\Domain\Enums\EnrollmentOrderType;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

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

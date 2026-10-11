<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\StudentTransferFactory;
use Contingent\Domain\Enums\StudentTransferStatus;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\Tenancy\BelongsToRelatedTenant;
use Edufy\Kernel\Tenancy\RelatedTenantRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $student_id
 * @property string|null $from_school_id
 * @property string|null $to_school_id
 * @property string|null $from_enrollment_id
 * @property string|null $to_enrollment_id
 * @property StudentTransferStatus $status
 * @property string $initiated_by
 * @property string|null $reason
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $agreed_exit_date
 * @property string|null $resolution_note
 * @property string|null $exit_order_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_student_transfers')]
final class StudentTransfer extends Model implements RelatedTenantRecord
{
    /** @use HasFactory<StudentTransferFactory> */
    use BelongsToRelatedTenant, HasFactory, HasStateMachine, HasUuids;

    /** @return array{0: string, 1: null} */
    public static function schoolRelation(): array
    {
        return ['from_school_id', null];
    }

    public static function bootBelongsToRelatedTenant(): void
    {
        self::addGlobalScope('related-school', function (Builder $builder): void {
            $school = app(TenantContext::class)->key()->storedId();
            if ($school === null) {
                throw new LogicException('Transfer requires an explicit school.');
            }
            $builder->where(function (Builder $query) use ($school): void {
                $query->where(column: 'idt_student_transfers.from_school_id', operator: '=', value: $school)
                    ->orWhere(column: 'idt_student_transfers.to_school_id', operator: '=', value: $school);
            });
            $builder->beforeQuery(fn () => TenantKey::assertColumn(app(TenantContext::class), $school));
        });
    }

    /** @param array<string, mixed> $values */
    public function assertRelatedSchoolValues(array $values, bool $required = false): void
    {
        $school = app(TenantContext::class)->key()->storedId();
        if ($school === null) {
            throw new LogicException('Transfer requires an explicit school.');
        }
        if (! $required && ! array_key_exists('from_school_id', $values) && ! array_key_exists('to_school_id', $values)) {
            return;
        }
        // Endpoint edits through partial bulk updates would bypass visibility of the resulting row.
        if (! $required && (! array_key_exists('from_school_id', $values) || ! array_key_exists('to_school_id', $values))) {
            throw new LogicException('Transfer endpoint changes require both endpoints.');
        }
        if (($values['from_school_id'] ?? null) !== $school && ($values['to_school_id'] ?? null) !== $school) {
            throw new LogicException('Transfer is outside both involved schools.');
        }
    }

    /** @param Builder<static> $query @return Builder<static> */
    protected function setKeysForSaveQuery($query)
    {
        $school = app(TenantContext::class)->key()->storedId();

        return $query->where(column: $this->getKeyName(), operator: '=', value: $this->getKeyForSaveQuery())->where(function (Builder $builder) use ($school): void {
            $builder->where(column: 'idt_student_transfers.from_school_id', operator: '=', value: $school)
                ->orWhere(column: 'idt_student_transfers.to_school_id', operator: '=', value: $school);
        });
    }

    protected function performDeleteOnModel()
    {
        self::query()->whereKey($this->getKey())->delete();
        $this->exists = false;
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return ['status' => StudentTransferStatus::class, 'requested_at' => 'immutable_datetime', 'agreed_exit_date' => 'immutable_date:Y-m-d', 'completed_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): StudentTransferFactory
    {
        return StudentTransferFactory::new();
    }
}

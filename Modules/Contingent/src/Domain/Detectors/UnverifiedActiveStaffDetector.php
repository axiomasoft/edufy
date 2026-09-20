<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Database\Query\Builder;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

final readonly class UnverifiedActiveStaffDetector
{
    /** @return list<string> */
    public function schoolStaffIds(): array
    {
        return TypedArray::stringList(
            SchoolStaff::withoutGlobalScope(BelongsToSchoolScope::class)
                ->where('idt_school_staff.is_active', true)
                ->whereNotExists(function (Builder $query): void {
                    $query->select('verification.id')
                        ->from('idt_staff_verifications as verification')
                        ->whereColumn('verification.school_staff_id', 'idt_school_staff.id')
                        ->where('verification.status', 'approved');
                })
                ->orderBy('idt_school_staff.id')
                ->pluck('idt_school_staff.id')
        );
    }
}

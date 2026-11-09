<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class UnverifiedActiveStaffDetector
{
    /** @return list<string> */
    public function schoolStaffIds(): array
    {
        return TypedArray::stringList(
            DB::table('idt_school_staff')
                ->where('is_active', true)
                ->whereNotExists(function (Builder $query): void {
                    $query->select('verification.id')
                        ->from('idt_staff_verifications as verification')
                        ->whereColumn('verification.school_staff_id', 'idt_school_staff.id')
                        ->where('verification.status', 'approved');
                })
                ->orderBy('id')
                ->pluck('id')
        );
    }
}

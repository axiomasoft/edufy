<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\StudentTransfer;
use Illuminate\Database\Eloquent\Builder;

/** Shared predicate for completed transfers whose historical enrollment endpoints disagree. */
final readonly class CompletedTransferHistoricalMismatchQuery
{
    /** @return list<string> */
    public function completedTransferIds(): array
    {
        return TypedArray::stringList(
            StudentTransfer::withoutGlobalScope('related-school')
                ->from('idt_student_transfers as xfer')
                ->leftJoin('idt_school_enrollments as donor', 'donor.id', '=', 'xfer.from_enrollment_id')
                ->leftJoin('idt_school_enrollments as recipient', 'recipient.id', '=', 'xfer.to_enrollment_id')
                ->where('xfer.status', 'completed')
                ->where(function (Builder $query): void {
                    $query->where(function (Builder $query): void {
                        $query->whereNotNull('xfer.from_school_id')
                            ->where(function (Builder $query): void {
                                $query->whereNull('donor.id')
                                    ->orWhereColumn('donor.school_id', '!=', 'xfer.from_school_id')
                                    ->orWhereColumn('donor.student_id', '!=', 'xfer.student_id')
                                    ->orWhere('donor.status', '!=', 'left');
                            });
                    })->orWhere(function (Builder $query): void {
                        $query->whereNotNull('xfer.to_school_id')
                            ->where(function (Builder $query): void {
                                $query->whereNull('recipient.id')
                                    ->orWhereColumn('recipient.school_id', '!=', 'xfer.to_school_id')
                                    ->orWhereColumn('recipient.student_id', '!=', 'xfer.student_id');
                            });
                    });
                })
                ->orderBy('xfer.id')
                ->pluck('xfer.id')
        );
    }
}

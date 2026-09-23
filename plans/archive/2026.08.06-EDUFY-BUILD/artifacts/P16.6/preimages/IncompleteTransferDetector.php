<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class IncompleteTransferDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        return DB::table('idt_student_transfers as transfer')
            ->leftJoin('idt_school_enrollments as donor', 'donor.id', '=', 'transfer.from_enrollment_id')
            ->where('transfer.status', 'completed')
            ->where(function ($query): void {
                $query->whereNull('transfer.to_enrollment_id')
                    ->orWhereIn('donor.status', ['active', 'academic_leave']);
            })
            ->orderBy('transfer.id')
            ->pluck('transfer.id')
            ->all();
    }
}

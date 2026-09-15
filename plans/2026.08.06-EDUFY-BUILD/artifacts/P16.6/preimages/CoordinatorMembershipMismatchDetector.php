<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class CoordinatorMembershipMismatchDetector
{
    /** @return list<string> Completed transfer IDs whose source/destination episodes disagree. */
    public function transferIds(): array
    {
        return DB::table('idt_student_transfers as transfer')
            ->leftJoin('idt_school_enrollments as donor', 'donor.id', '=', 'transfer.from_enrollment_id')
            ->leftJoin('idt_school_enrollments as recipient', 'recipient.id', '=', 'transfer.to_enrollment_id')
            ->where('transfer.status', 'completed')
            ->where(function ($query): void {
                $query->whereNull('donor.id')
                    ->orWhereNull('recipient.id')
                    ->orWhere('donor.status', '!=', 'left')
                    ->orWhereNotIn('recipient.status', ['active', 'academic_leave']);
            })
            ->orderBy('transfer.id')
            ->pluck('transfer.id')
            ->all();
    }
}

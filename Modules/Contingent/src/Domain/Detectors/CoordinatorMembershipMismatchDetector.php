<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class CoordinatorMembershipMismatchDetector
{
    /** @return list<string> Completed transfer IDs whose required historical episodes disagree. */
    public function transferIds(): array
    {
        return DB::table('idt_student_transfers as transfer')
            ->leftJoin('idt_school_enrollments as donor', 'donor.id', '=', 'transfer.from_enrollment_id')
            ->leftJoin('idt_school_enrollments as recipient', 'recipient.id', '=', 'transfer.to_enrollment_id')
            ->where('transfer.status', 'completed')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->whereNotNull('transfer.from_school_id')
                        ->where(function (Builder $query): void {
                            $query->whereNull('donor.id')
                                ->orWhereColumn('donor.school_id', '!=', 'transfer.from_school_id')
                                ->orWhereColumn('donor.student_id', '!=', 'transfer.student_id')
                                ->orWhere('donor.status', '!=', 'left');
                        });
                })->orWhere(function (Builder $query): void {
                    $query->whereNotNull('transfer.to_school_id')
                        ->where(function (Builder $query): void {
                            $query->whereNull('recipient.id')
                                ->orWhereColumn('recipient.school_id', '!=', 'transfer.to_school_id')
                                ->orWhereColumn('recipient.student_id', '!=', 'transfer.student_id');
                        });
                });
            })
            ->orderBy('transfer.id')
            ->pluck('transfer.id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
    }
}

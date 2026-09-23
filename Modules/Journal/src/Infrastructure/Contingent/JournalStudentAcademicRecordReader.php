<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Contingent;

use Contingent\Contracts\StudentAcademicRecord;
use Contingent\Contracts\StudentAcademicRecordReader;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;

final readonly class JournalStudentAcademicRecordReader implements StudentAcademicRecordReader
{
    public function forStudent(string $studentId): StudentAcademicRecord
    {
        $admissions = GiaAdmission::query()->where(column: 'student_id', operator: '=', value: $studentId)->orderBy(column: 'decided_on')->get()->map(fn (GiaAdmission $admission): array => ['id' => $admission->id, 'level' => $admission->level, 'status' => $admission->status->value, 'decided_on' => $admission->decided_on?->toDateString()])->all();
        $results = GiaResult::query()->where(column: 'student_id', operator: '=', value: $studentId)->orderBy(column: 'held_on')->get()->map(fn (GiaResult $result): array => ['id' => $result->id, 'discipline_id' => $result->discipline_id, 'exam_form' => $result->exam_form->value, 'held_on' => $result->held_on->toDateString(), 'passed' => $result->passed])->all();

        return new StudentAcademicRecord(
            hasOpenAcademicDebt: AcademicDebt::query()->where(column: 'student_id', operator: '=', value: $studentId)->where(column: 'status', operator: '=', value: 'open')->exists(),
            giaAdmissions: array_values($admissions),
            giaResults: array_values($results),
        );
    }

    public function hasOpenAcademicDebt(string $studentId, string $academicYearId): bool
    {
        return AcademicDebt::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'academic_year_id', operator: '=', value: $academicYearId)
            ->where(column: 'status', operator: '=', value: 'open')
            ->exists();
    }

    public function allAcademicDebtsLiquidated(string $studentId, string $academicYearId): bool
    {
        $debts = AcademicDebt::query()
            ->where('student_id', $studentId)->where('academic_year_id', $academicYearId);

        return (clone $debts)->exists()
            && $debts->where('status', '!=', 'liquidated')->doesntExist();
    }

    /** @param list<string> $resolutions */
    public function hasExpiredAcademicDebt(string $studentId, string $academicYearId, array $resolutions): bool
    {
        return AcademicDebt::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'academic_year_id', operator: '=', value: $academicYearId)
            ->where(column: 'status', operator: '=', value: 'expired')
            ->whereIn(column: 'resolution', values: $resolutions)
            ->exists();
    }
}

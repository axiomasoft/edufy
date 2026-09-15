<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Domain\Models\PromotionFact;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;

final readonly class PromotionState
{
    public function __construct(private StudentAcademicRecordReader $records) {}

    /** @param array<string, mixed> $subject */
    public function basis(array $subject): ?PromotionFact
    {
        if (! is_string($subject['id'] ?? null) || ! is_string($subject['student_id'] ?? null) || ! is_string($subject['school_id'] ?? null)) {
            return null;
        }

        return PromotionFact::query()
            ->where('to_enrollment_id', $subject['id'])
            ->where('student_id', $subject['student_id'])
            ->where('school_id', $subject['school_id'])
            ->where('edge', 'promotion.promote_conditionally')
            ->first();
    }

    /** @param array<string, mixed> $subject */
    public function read(array $subject): string
    {
        if (($subject['is_active'] ?? false) !== true) {
            return 'resolved';
        }
        if (($subject['conditional_promotion'] ?? false) !== true) {
            return 'enrolled_current_year';
        }
        $basis = $this->basis($subject);
        if ($basis === null) {
            return 'missing_promotion_basis';
        }
        $resolution = PromotionFact::query()->where('from_enrollment_id', $subject['id'])->where('stage', 'debt_resolution')->first();
        if (($resolution?->edge === 'promotion.clear_debt'
                && $this->records->allAcademicDebtsLiquidated(studentId: $basis->student_id, academicYearId: $basis->academic_year_id))
            || ($resolution?->edge === 'promotion.reroute_after_debt'
                && $this->records->hasExpiredAcademicDebt(studentId: $basis->student_id, academicYearId: $basis->academic_year_id, resolutions: ['adapted_program', 'individual_plan']))) {
            return 'promoted';
        }
        if ($this->records->hasOpenAcademicDebt(studentId: $basis->student_id, academicYearId: $basis->academic_year_id)) {
            return 'promoted_conditionally';
        }
        if ($this->records->allAcademicDebtsLiquidated(studentId: $basis->student_id, academicYearId: $basis->academic_year_id)) {
            return 'debt_liquidated';
        }

        return 'debt_resolution_required';
    }

    /** Verify persisted effects; the Action return value is deliberately irrelevant.
     * @param  array<string, mixed>  $subject
     */
    public function verify(array $subject, string $target): bool
    {
        if (! is_string($subject['id'] ?? null)) {
            return false;
        }
        $fact = PromotionFact::query()->where('from_enrollment_id', $subject['id'])
            ->where('stage', ($subject['is_active'] ?? false) === true || ($subject['left_reason'] ?? null) === 'debt_not_liquidated' ? 'debt_resolution' : 'annual')->first();
        if ($fact === null || $fact->student_id !== ($subject['student_id'] ?? null) || $fact->school_id !== ($subject['school_id'] ?? null)) {
            return false;
        }
        $outcome = match ($fact->edge) {
            'promotion.promote', 'promotion.clear_debt', 'promotion.reroute_after_debt' => 'promoted',
            'promotion.retain', 'promotion.retain_after_debt' => 'retained',
            'promotion.graduate' => 'graduated',
            'promotion.promote_conditionally' => 'promoted_conditionally',
            default => null,
        };
        if ($outcome !== $target) {
            return false;
        }
        if ($fact->edge === 'promotion.graduate') {
            return ($subject['is_active'] ?? true) === false && ($subject['left_reason'] ?? null) === 'year_end'
                && SchoolEnrollment::query()->where('student_id', $fact->student_id)->where('school_id', $fact->school_id)
                    ->where('status', 'left')->where('exit_basis', 'graduation')->where('left_at', $subject['left_at'])->exists();
        }
        $next = StudentEnrollment::query()->whereKey($fact->to_enrollment_id)->first();
        if ($next === null || ! $next->is_active || $next->student_id !== $fact->student_id || $next->school_id !== $fact->school_id) {
            return false;
        }
        if (in_array($fact->edge, ['promotion.clear_debt', 'promotion.reroute_after_debt'], true)) {
            return $next->id === $subject['id'] && $this->read($subject) === 'promoted';
        }

        return ($subject['is_active'] ?? true) === false
            && ($subject['left_reason'] ?? null) === ($fact->edge === 'promotion.retain_after_debt' ? 'debt_not_liquidated' : 'year_end')
            && $next->conditional_promotion === ($fact->edge === 'promotion.promote_conditionally');
    }
}

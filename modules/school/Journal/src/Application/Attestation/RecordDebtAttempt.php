<?php

declare(strict_types=1);

namespace Journal\Application\Attestation;

use Carbon\CarbonImmutable;
use Contingent\Contracts\StudentEducationLifecycle;
use Illuminate\Support\Facades\DB;
use Journal\Application\Policies\JournalPolicy;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\AcademicDebtAttempt;

final readonly class RecordDebtAttempt
{
    public function __construct(private StudentEducationLifecycle $education, private JournalPolicy $policy) {}

    public function schedule(string $debtId, int $attemptNo, string $scheduledOn, bool $byCommission, string $actorId, ?string $commissionRef = null): AcademicDebtAttempt
    {
        return DB::transaction(function () use ($debtId, $attemptNo, $scheduledOn, $byCommission, $actorId, $commissionRef): AcademicDebtAttempt {
            $debt = AcademicDebt::query()->whereKey($debtId)->lockForUpdate()->firstOrFail();
            $this->policy->write(actorId: $actorId, subjectId: $debt->class_subject_id);
            if (! in_array($attemptNo, [1, 2], true) || $byCommission !== ($attemptNo === 2)
                || ($byCommission && trim($commissionRef ?? '') === '')
                || AcademicDebtAttempt::query()->where('debt_id', $debtId)->where('attempt_no', $attemptNo)->exists()
                || ($attemptNo === 2 && ! AcademicDebtAttempt::query()->where('debt_id', $debtId)->where('attempt_no', 1)->whereIn('result', ['failed', 'no_show'])->exists())) {
                throw new JournalException('Debt attempt must be unique, ordered and the second held by a commission.');
            }
            $this->assertDeadline(debt: $debt, date: $scheduledOn);

            return AcademicDebtAttempt::query()->create(['debt_id' => $debtId, 'attempt_no' => $attemptNo, 'scheduled_on' => $scheduledOn, 'by_commission' => $byCommission, 'commission_ref' => $commissionRef, 'recorded_by' => $actorId]);
        });
    }

    public function record(string $attemptId, string $heldOn, string $result, string $actorId): void
    {
        DB::transaction(function () use ($attemptId, $heldOn, $result, $actorId): void {
            $attempt = AcademicDebtAttempt::query()->findOrFail($attemptId);
            $debt = AcademicDebt::query()->whereKey($attempt->debt_id)->lockForUpdate()->firstOrFail();
            $attempt = AcademicDebtAttempt::query()->whereKey($attemptId)->lockForUpdate()->firstOrFail();
            $this->policy->write(actorId: $actorId, subjectId: $debt->class_subject_id);
            if ($attempt->held_on !== null || ! in_array($result, ['passed', 'failed', 'no_show'], true)) {
                throw new JournalException('Debt attempt is already recorded or has an invalid result.');
            }
            $this->assertDeadline(debt: $debt, date: $heldOn);
            $attempt->update(['held_on' => $heldOn, 'result' => $result, 'recorded_by' => $actorId]);
            $debt->update(['attempts_used' => AcademicDebtAttempt::query()->where('debt_id', $debt->id)->whereNotNull('held_on')->count()]);
        });
    }

    public function assertDeadline(AcademicDebt $debt, string $date): void
    {
        $at = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        if ($at === null || $at->format('Y-m-d') !== $date || $at->lessThan($debt->opened_on)) {
            throw new JournalException('Invalid debt attempt date.');
        }
        $intervals = $this->education->leaves(studentId: $debt->student_id);
        foreach (AbsenceEpisode::query()->where('student_id', $debt->student_id)->where('reason', 'sick')->where('status', 'confirmed')->get() as $episode) {
            $intervals[] = ['start' => $episode->starts_on->format('Y-m-d'), 'end' => $episode->ends_on?->addDay()->format('Y-m-d')];
        }
        usort($intervals, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $excluded = 0;
        $cursor = $debt->opened_on;
        foreach ($intervals as $interval) {
            $start = CarbonImmutable::parse($interval['start'])->max($cursor);
            $end = ($interval['end'] === null ? $at : CarbonImmutable::parse($interval['end']))->min($at);
            if ($end->greaterThan($start)) {
                $excluded += (int) $start->diffInDays($end);
                $cursor = $end;
            }
        }
        $available = (int) $debt->opened_on->diffInDays($debt->opened_on->addYear());
        if ((int) $debt->opened_on->diffInDays($at) - $excluded > $available) {
            throw new JournalException('Academic debt annual deadline exceeded after excluding illness and academic leave.');
        }
    }
}

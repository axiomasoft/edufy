<?php

declare(strict_types=1);

namespace Journal\Application\Disputes;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Application\Policies\JournalPolicy;
use Journal\Contracts\DisputeResolver;
use Journal\Contracts\DisputeResult;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Enums\MarkDisputeStatus;
use Journal\Domain\Events\DisputeOpened;
use Journal\Domain\Events\DisputeResolved;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\MarkDispute;

final readonly class MarkDisputeWriter implements DisputeWriter
{
    public function __construct(private JournalPolicy $policy, private DisputeResolver $resolver, private JournalEvents $events) {}

    public function open(string $markId, string $reason, string $actorId): DisputeResult
    {
        if (trim($reason) === '') {
            throw new JournalException('Укажите основание спора.');
        }

        // The guardianship check is an identity wire read: it runs before the row lock (D-22), and the locked
        // row must still belong to the student that was authorized.
        $studentId = Mark::query()->whereKey($markId)->value('student_id') ?? throw (new ModelNotFoundException)->setModel(Mark::class, [$markId]);
        $this->policy->dispute(actorId: $actorId, studentId: $studentId);

        return DB::transaction(callback: function () use ($markId, $reason, $actorId, $studentId): DisputeResult {
            $mark = Mark::query()->whereKey($markId)->lockForUpdate()->firstOrFail();
            if ($mark->student_id !== $studentId) {
                throw new JournalException('Оценка изменилась, повторите запрос.');
            }
            if (MarkDispute::query()->where(column: 'mark_id', operator: '=', value: $markId)->whereIn(column: 'status', values: ['open', 'under_review'])->exists()) {
                throw new JournalException('По этой оценке уже открыт спор.');
            }
            $dispute = MarkDispute::query()->create(attributes: ['school_id' => $mark->school_id, 'mark_id' => $markId, 'raised_by' => $actorId, 'reason' => $reason, 'status' => 'open']);
            $this->events->publish(class: DisputeOpened::class, payload: ['dispute_id' => $dispute->id, 'mark_id' => $markId, 'student_id' => $mark->student_id], actorId: $actorId);

            return $this->result($dispute);
        });
    }

    public function review(string $disputeId, string $actorId): DisputeResult
    {
        return $this->transition(disputeId: $disputeId, actorId: $actorId, outcome: 'under_review', resolution: null);
    }

    public function resolve(string $disputeId, string $outcome, string $resolution, string $actorId): DisputeResult
    {
        if (! in_array($outcome, ['upheld', 'dismissed'], true) || trim($resolution) === '') {
            throw new JournalException('Укажите итог и обоснование разрешения спора.');
        }

        return $this->transition(disputeId: $disputeId, actorId: $actorId, outcome: $outcome, resolution: $resolution);
    }

    private function transition(string $disputeId, string $actorId, string $outcome, ?string $resolution): DisputeResult
    {
        return DB::transaction(callback: function () use ($disputeId, $actorId, $outcome, $resolution): DisputeResult {
            $dispute = MarkDispute::query()->whereKey($disputeId)->lockForUpdate()->firstOrFail();
            $mark = Mark::query()->findOrFail($dispute->mark_id);
            $subject = $this->policy->subject($mark->class_subject_id);
            $this->resolver->authorize(actorId: $actorId, gradedBy: $mark->graded_by, classId: $subject->classId);
            $expected = $outcome === 'under_review' ? 'open' : 'under_review';
            if ($dispute->status->value !== $expected) {
                throw new JournalException('Недопустимый переход состояния спора.');
            }
            $dispute->status = MarkDisputeStatus::from($outcome);
            if ($outcome !== 'under_review') {
                $dispute->resolved_by = $actorId;
                $dispute->resolved_at = CarbonImmutable::now();
                $dispute->resolution = $resolution;
            }
            $dispute->save();
            if ($outcome !== 'under_review') {
                $this->events->publish(class: DisputeResolved::class, payload: ['dispute_id' => $disputeId, 'mark_id' => $mark->id, 'student_id' => $mark->student_id, 'outcome' => $outcome], actorId: $actorId);
            }

            return $this->result($dispute);
        });
    }

    private function result(MarkDispute $dispute): DisputeResult
    {
        return new DisputeResult(id: $dispute->id, status: $dispute->status->value, correctionRequired: $dispute->status === MarkDisputeStatus::Upheld, markId: $dispute->mark_id);
    }
}

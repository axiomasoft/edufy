<?php

declare(strict_types=1);

namespace Journal\Infrastructure;

use DateTimeImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Journal\Application\Ports\Identity\CanonicalAccountResolver;
use Journal\Contracts\ParentDigestReader;
use Journal\Domain\Enums\MarkDisputeStatus;
use Journal\Domain\Enums\SubmissionStatus;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\MarkDispute;
use Journal\Domain\Models\Submission;

final readonly class ParentDigestEloquentReader implements ParentDigestReader
{
    public function openDisputeCount(string $studentId, ?string $schoolId): int
    {
        $marks = Mark::query()->whereIn('student_id', app(CanonicalAccountResolver::class)->historyIds($studentId));
        if ($schoolId !== null) {
            $marks->where(column: 'school_id', operator: '=', value: $schoolId);
        }
        /** @var list<string> $markIds */
        $markIds = $marks->pluck(column: 'id')->all();
        if ($markIds === []) {
            return 0;
        }

        return MarkDispute::query()
            ->whereIn(column: 'mark_id', values: $markIds)
            ->whereIn(column: 'status', values: [MarkDisputeStatus::Open->value, MarkDisputeStatus::UnderReview->value])
            ->count();
    }

    public function pendingHomeworkCount(string $studentId, ?string $schoolId): int
    {
        $query = Submission::query()
            ->whereIn('student_id', app(CanonicalAccountResolver::class)->historyIds($studentId))
            ->whereIn(column: 'status', values: [
                SubmissionStatus::Assigned->value,
                SubmissionStatus::Submitted->value,
                SubmissionStatus::AiChecked->value,
                SubmissionStatus::TeacherReviewed->value,
                SubmissionStatus::Late->value,
            ]);

        if ($schoolId !== null) {
            $query->where(column: 'school_id', operator: '=', value: $schoolId);
        }

        return $query->count();
    }

    public function markTimestamp(string $markId): ?DateTimeImmutable
    {
        $mark = Mark::query()->find($markId);

        return $mark?->created_at?->toDateTimeImmutable();
    }

    public function markTimestamps(array $markIds): array
    {
        if ($markIds === []) {
            return [];
        }

        /** @var array<string, ?DateTimeImmutable> $timestamps */
        $timestamps = array_fill_keys($markIds, null);
        foreach (Mark::query()->whereIn(column: 'id', values: $markIds)->get(['id', 'created_at']) as $mark) {
            $timestamps[$mark->id] = $mark->created_at->toDateTimeImmutable();
        }

        return $timestamps;
    }

    public function markIdsForStudent(string $studentId, ?string $schoolId): array
    {
        $query = Mark::query()->whereIn('student_id', app(CanonicalAccountResolver::class)->historyIds($studentId));
        if ($schoolId !== null) {
            $query->where(column: 'school_id', operator: '=', value: $schoolId);
        }

        return ModelSnapshot::stringList($query->orderByDesc(column: 'created_at')->pluck(column: 'id')->all());
    }
}

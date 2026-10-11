<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Ai;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Ai\HomeworkIntegrityScan;

final readonly class HomeworkIntegrityScanAdapter implements HomeworkIntegrityScan
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<string> */
    public function returnedSubmissionIdsMissingMark(): array
    {
        return ModelSnapshot::stringList($this->submissions()
            ->where('status', 'returned')
            ->whereNull('mark_id')
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    /** @return list<string> */
    public function brokenAiConfirmedMarkIds(): array
    {
        $missingSubmission = ModelSnapshot::stringList($this->marks()
            ->where('source', 'ai_confirmed')
            ->whereNull('submission_id')
            ->orderBy('id')
            ->pluck('id')
            ->all());

        $schoolId = $this->tenant->isPlatform() ? null : $this->tenant->key()->storedId();
        $brokenPair = ModelSnapshot::stringList($this->marks()
            ->where('source', 'ai_confirmed')
            ->whereNotNull('submission_id')
            ->whereNotExists(function (QueryBuilder $submission) use ($schoolId): void {
                $submission->select('jrn_submissions.id')
                    ->from('jrn_submissions')
                    ->whereColumn('jrn_submissions.id', 'jrn_marks.submission_id')
                    ->where('jrn_submissions.status', 'returned')
                    ->whereColumn('jrn_submissions.mark_id', 'jrn_marks.id')
                    ->whereColumn('jrn_submissions.ai_task_id', 'jrn_marks.ai_task_id')
                    ->whereColumn('jrn_submissions.school_id', 'jrn_marks.school_id');
                if ($schoolId !== null) {
                    $submission->where('jrn_submissions.school_id', $schoolId);
                }
            })
            ->orderBy('id')
            ->pluck('id')
            ->all());

        $ids = array_values(array_unique([...$missingSubmission, ...$brokenPair]));
        sort($ids);

        return $ids;
    }

    /** @return list<array{id: string, ai_task_id: string}> */
    public function aiConfirmedMarksWithTask(): array
    {
        return $this->idTaskPairs($this->marks()
            ->whereNotNull('ai_task_id')
            ->where('source', 'ai_confirmed')
            ->orderBy('id')
            ->get(['id', 'ai_task_id']));
    }

    /** @return list<array{id: string, ai_task_id: string}> */
    public function returnedSubmissionsWithTask(): array
    {
        return $this->idTaskPairs($this->submissions()
            ->where('status', 'returned')
            ->whereNotNull('ai_task_id')
            ->orderBy('id')
            ->get(['id', 'ai_task_id']));
    }

    private function marks(): QueryBuilder
    {
        return $this->constrainSchool(query: DB::table('jrn_marks'), table: 'jrn_marks');
    }

    private function submissions(): QueryBuilder
    {
        return $this->constrainSchool(query: DB::table('jrn_submissions'), table: 'jrn_submissions');
    }

    private function constrainSchool(QueryBuilder $query, string $table): QueryBuilder
    {
        if ($this->tenant->isPlatform()) {
            return $query;
        }

        $schoolId = $this->tenant->key()->storedId();
        if ($schoolId === null) {
            return $query->whereNull("{$table}.school_id");
        }

        return $query->where("{$table}.school_id", $schoolId);
    }

    /**
     * @param  iterable<object>  $rows
     * @return list<array{id: string, ai_task_id: string}>
     */
    private function idTaskPairs(iterable $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            $id = $row->id ?? null;
            $taskId = $row->ai_task_id ?? null;
            if (! is_string($id) || ! is_string($taskId)) {
                continue;
            }
            $pairs[] = ['id' => $id, 'ai_task_id' => $taskId];
        }

        return $pairs;
    }
}

<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Illuminate\Support\Facades\DB;

final readonly class ReadKnowledgeAggregate
{
    public function forStudent(string $studentId): KnowledgeAggregate
    {
        /** @var object{discipline_count:int,topic_count:int,avg_mastery:float|null,total_sessions:int|null,total_errors:int|null}|null $row */
        $row = DB::query()
            ->from((new KnowledgeMapEntry)->getTable())
            ->where('student_id', $studentId)
            ->selectRaw(expression: 'COUNT(DISTINCT discipline_id) AS discipline_count')
            ->selectRaw(expression: 'COUNT(*) AS topic_count')
            ->selectRaw(expression: 'AVG(mastery) AS avg_mastery')
            ->selectRaw(expression: 'COALESCE(SUM(sessions_count), 0) AS total_sessions')
            ->selectRaw(expression: 'COALESCE(SUM(error_count), 0) AS total_errors')
            ->first();

        if ($row === null) {
            return new KnowledgeAggregate(
                studentId: $studentId,
                disciplineCount: 0,
                topicCount: 0,
                averageMastery: 0.0,
                totalSessions: 0,
                totalErrors: 0,
            );
        }

        return new KnowledgeAggregate(
            studentId: $studentId,
            disciplineCount: (int) $row->discipline_count,
            topicCount: (int) $row->topic_count,
            averageMastery: round((float) ($row->avg_mastery ?? 0), 4),
            totalSessions: (int) $row->total_sessions,
            totalErrors: (int) $row->total_errors,
        );
    }
}

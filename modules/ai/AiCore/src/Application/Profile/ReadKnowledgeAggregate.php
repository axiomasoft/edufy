<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Contracts\KnowledgeAggregate;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class ReadKnowledgeAggregate
{
    public function forStudent(string $studentId): KnowledgeAggregate
    {
        /** @var object{discipline_count:int,topic_count:int,avg_mastery:float|null,total_sessions:int|null,total_errors:int|null}|null $row */
        RuntimeOwnerAdmission::requireFor('ai.application.profile.readknowledgeaggregate.forStudent', 'ai');
        $row = DB::query()
            ->from((new KnowledgeMapEntry)->getTable())
            ->where('student_id', $studentId)
            ->where('excluded_from_aggregate', false)
            ->whereNull('tombstoned_at')
            ->select([
                DB::raw('COUNT(DISTINCT discipline_id) AS discipline_count'),
                DB::raw('COUNT(*) AS topic_count'),
                DB::raw('AVG(mastery) AS avg_mastery'),
                DB::raw('COALESCE(SUM(sessions_count), 0) AS total_sessions'),
                DB::raw('COALESCE(SUM(error_count), 0) AS total_errors'),
            ])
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

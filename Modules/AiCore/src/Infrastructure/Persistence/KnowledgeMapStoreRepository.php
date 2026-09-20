<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final class KnowledgeMapStoreRepository
{
    public function upsert(string $studentId, string $disciplineId, KnowledgeRunDelta $delta, ?string $kbTopicId = null): KnowledgeMapEntry
    {
        return DB::transaction(function () use ($studentId, $disciplineId, $delta, $kbTopicId): KnowledgeMapEntry {
            $query = KnowledgeMapEntry::query()
                ->where('student_id', $studentId)
                ->where('discipline_id', $disciplineId)
                ->where('topic', $delta->topic);

            if ($delta->subtopic === null) {
                $query->whereNull('subtopic');
            } else {
                $query->where('subtopic', $delta->subtopic);
            }

            /** @var KnowledgeMapEntry|null $existing */
            $existing = $query->lockForUpdate()->first();

            if ($existing !== null) {
                $patterns = $existing->error_patterns ?? [];
                if ($delta->errorPatterns !== null) {
                    foreach ($delta->errorPatterns as $key => $count) {
                        $patterns[$key] = ModelSnapshot::intFromScalar($patterns[$key] ?? 0)
                            + ModelSnapshot::intFromScalar($count);
                    }
                }

                $fill = [
                    'mastery' => $delta->mastery,
                    'sessions_count' => $existing->sessions_count + $delta->sessionsIncrement,
                    'error_count' => $existing->error_count + $delta->errorsIncrement,
                    'error_patterns' => $patterns === [] ? null : $patterns,
                    'last_practiced_at' => now(),
                ];
                if ($kbTopicId !== null) {
                    $fill['kb_topic_id'] = $kbTopicId;
                }
                $existing->forceFill($fill)->save();

                return $existing->refresh();
            }

            return KnowledgeMapEntry::query()->create(attributes: [
                'student_id' => $studentId,
                'discipline_id' => $disciplineId,
                'topic' => $delta->topic,
                'subtopic' => $delta->subtopic,
                'kb_topic_id' => $kbTopicId,
                'mastery' => $delta->mastery,
                'sessions_count' => $delta->sessionsIncrement,
                'error_count' => $delta->errorsIncrement,
                'error_patterns' => $delta->errorPatterns,
                'last_practiced_at' => now(),
            ]);
        });
    }
}

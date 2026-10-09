<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Persistence;

use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler;
use AiCore\Application\Ports\Identity\ConsentHistory;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final class KnowledgeMapStoreRepository
{
    public function __construct(private ConsentHistory|false|null $history = null,
        private TenantContext|false|null $tenant = null,
        private ConsentRevocationHandler|false|null $consent = null) {}

    public function upsert(string $studentId, string $disciplineId, KnowledgeRunDelta $delta, ?string $kbTopicId = null): KnowledgeMapEntry
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.persistence.knowledgemapstorerepository.upsert');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->history, \AiCore\Application\Ports\Identity\ConsentHistory::class)->synchronized(studentId: $studentId, operation: function () use ($studentId, $disciplineId, $delta, $kbTopicId): KnowledgeMapEntry {
            // Person-level legacy callers have no school origin; scoped callers retain theirs.
            try {
                $schoolId = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId();
            } catch (\LogicException) {
                $schoolId = null;
            }
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consent, \AiCore\Infrastructure\Lifecycle\ConsentRevocationHandler::class)->assertProfileUpdatesAllowed(studentId: $studentId, schoolId: $schoolId);
            $query = KnowledgeMapEntry::query()
                ->where('student_id', $studentId)
                ->where('source_school_id', $schoolId)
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
                'source_school_id' => $schoolId,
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

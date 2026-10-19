<?php

declare(strict_types=1);

namespace Analytics\Application\Digest;

use Analytics\Application\Ports\Ai\ParentDigestArtifactReader;
use Analytics\Application\Ports\Identity\ParentRelationshipReader;
use Analytics\Domain\Models\ParentDigest;
use DateTimeImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use Journal\Contracts\ParentDigestReader;
use Journal\Contracts\ParentVisibility;

final readonly class ParentDigestProjector
{
    public function __construct(
        private ParentRelationshipReader $parents,
        private ParentDigestReader $journal,
        private ParentVisibility $visibility,
        private ParentDigestArtifactReader $artifacts,
        private TenantContext $tenant,
    ) {}

    public function projectStudentEvent(
        string $studentId,
        ?string $schoolId,
        DateTimeImmutable $at,
    ): bool {
        $parentMap = $this->parents->parentsForStudents(studentIds: [$studentId]);
        /** @var list<string> $parentIds */
        $parentIds = $parentMap[$studentId] ?? [];
        if ($parentIds === []) {
            return false;
        }

        $changed = false;
        foreach ($parentIds as $parentId) {
            $changed = $this->upsertRow(
                parentId: $parentId,
                studentId: $studentId,
                schoolId: $schoolId,
                at: $at,
            ) || $changed;
        }

        return $changed;
    }

    public function projectAiTask(string $taskId, string $agentCode, DateTimeImmutable $at): bool
    {
        if (! in_array($agentCode, ['lesson_summary', 'recommendations'], true)) {
            return false;
        }

        $artifact = $this->artifacts->forTask(taskId: $taskId, agentCode: $agentCode);
        if ($artifact->studentId === null) {
            return false;
        }

        $parentMap = $this->parents->parentsForStudents(studentIds: [$artifact->studentId]);
        /** @var list<string> $parentIds */
        $parentIds = $parentMap[$artifact->studentId] ?? [];
        if ($parentIds === []) {
            return false;
        }

        $changed = false;
        foreach ($parentIds as $parentId) {
            $changed = $this->upsertRow(
                parentId: $parentId,
                studentId: $artifact->studentId,
                schoolId: $this->tenant->key()->storedId(),
                at: $at,
                latestSummaryId: $artifact->latestSummaryId,
                latestRecommendationId: $artifact->latestRecommendationId,
                incrementUnreadSummaries: $agentCode === 'lesson_summary',
            ) || $changed;
        }

        return $changed;
    }

    private function upsertRow(
        string $parentId,
        string $studentId,
        ?string $schoolId,
        DateTimeImmutable $at,
        ?string $latestSummaryId = null,
        ?string $latestRecommendationId = null,
        bool $incrementUnreadSummaries = false,
    ): bool {
        $operation = function () use (
            $parentId,
            $studentId,
            $schoolId,
            $at,
            $latestSummaryId,
            $latestRecommendationId,
            $incrementUnreadSummaries,
        ): bool {
            $existing = ParentDigest::query()
                ->where(column: 'parent_id', operator: '=', value: $parentId)
                ->where(column: 'student_id', operator: '=', value: $studentId)
                ->when(
                    value: $schoolId === null,
                    callback: fn ($query) => $query->whereNull(columns: 'school_id'),
                    default: fn ($query) => $query->where(column: 'school_id', operator: '=', value: $schoolId),
                )
                ->first();

            $lastMarkAt = $this->latestVisibleMarkAt(
                studentId: $studentId,
                schoolId: $schoolId,
                parentId: $parentId,
                at: $at,
            );

            $payload = [
                'last_mark_at' => $lastMarkAt?->format('Y-m-d H:i:sP'),
                'open_disputes_count' => $this->journal->openDisputeCount(studentId: $studentId, schoolId: $schoolId),
                'pending_homework_count' => $this->journal->pendingHomeworkCount(studentId: $studentId, schoolId: $schoolId),
                'unread_summaries_count' => ($existing === null ? 0 : $existing->unread_summaries_count) + ($incrementUnreadSummaries ? 1 : 0),
                'latest_summary_id' => $latestSummaryId ?? $existing?->latest_summary_id,
                'latest_recommendation_id' => $latestRecommendationId ?? $existing?->latest_recommendation_id,
                'updated_at' => now('UTC'),
            ];

            if ($existing !== null && $this->samePayload(existing: $existing, payload: $payload)) {
                return false;
            }

            if ($existing === null) {
                ParentDigest::query()->create([
                    'id' => (string) Str::uuid7(),
                    'parent_id' => $parentId,
                    'student_id' => $studentId,
                    'school_id' => $schoolId,
                    ...$payload,
                ]);

                return true;
            }

            $existing->update($payload);

            return true;
        };

        if ($schoolId === null) {
            return $this->tenant->runFor(TenantKey::platform(), operation: $operation);
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), $operation);
    }

    private function latestVisibleMarkAt(
        string $studentId,
        ?string $schoolId,
        string $parentId,
        DateTimeImmutable $at,
    ): ?DateTimeImmutable {
        $markIds = $this->journal->markIdsForStudent(studentId: $studentId, schoolId: $schoolId);
        if ($markIds === []) {
            return null;
        }

        $visible = $this->visibility->marks(markIds: $markIds, parentId: $parentId, at: $at);
        /** @var list<string> $visibleIds */
        $visibleIds = [];
        foreach ($markIds as $markId) {
            if (($visible[$markId] ?? false) === true) {
                $visibleIds[] = $markId;
            }
        }
        if ($visibleIds === []) {
            return null;
        }

        $lastMarkAt = null;
        foreach ($this->journal->markTimestamps(markIds: $visibleIds) as $candidate) {
            if ($candidate !== null && ($lastMarkAt === null || $candidate > $lastMarkAt)) {
                $lastMarkAt = $candidate;
            }
        }

        return $lastMarkAt;
    }

    /** @param array<string, mixed> $payload */
    private function samePayload(ParentDigest $existing, array $payload): bool
    {
        $existingMark = $existing->last_mark_at?->format('Y-m-d H:i:sP');

        return $existingMark === ($payload['last_mark_at'] ?? null)
            && $existing->open_disputes_count === ModelSnapshot::intFromScalar($payload['open_disputes_count'] ?? 0)
            && $existing->pending_homework_count === ModelSnapshot::intFromScalar($payload['pending_homework_count'] ?? 0)
            && $existing->unread_summaries_count === ModelSnapshot::intFromScalar($payload['unread_summaries_count'] ?? 0)
            && (string) ($existing->latest_summary_id ?? '') === ModelSnapshot::stringValue($payload['latest_summary_id'] ?? '')
            && (string) ($existing->latest_recommendation_id ?? '') === ModelSnapshot::stringValue($payload['latest_recommendation_id'] ?? '');
    }
}

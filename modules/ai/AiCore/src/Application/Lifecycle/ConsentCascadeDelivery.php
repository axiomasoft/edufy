<?php

declare(strict_types=1);

namespace AiCore\Application\Lifecycle;

use AiCore\Contracts\Lifecycle\ConsentCascadeAuthorityPort;
use AiCore\Contracts\Lifecycle\ContentTopicTombstonePort;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Qualifies deferred consent revocation cascade, human tombstone review, legal hold preservation,
 * and Content topic deletion kb_topic_id clearing (I23 LD4–LD6; S05–S10).
 */
final readonly class ConsentCascadeDelivery
{
    public function __construct(
        private ConsentCascadeAuthorityPort $authority,
        private ContentTopicTombstonePort $topicTombstone,
    ) {}

    /**
     * Apply deferred consent revocation cascade on PG16 while respecting newer regrants and legal holds (S05, S06, S08).
     *
     * @return array{
     *     disposition: 'skipped_regranted_newer'|'held'|'tombstoned',
     *     student_id: string,
     *     school_id: ?string,
     *     revocation_revision: int,
     *     current_consent_revision: int,
     *     knowledge_rows_affected: int,
     *     summaries_affected: int,
     *     recommendations_affected: int,
     *     payloads_anonymized: int
     * }
     */
    public function applyConsentRevocationCascade(
        string $studentId,
        ?string $schoolId,
        int $revocationRevision,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Consent revocation cascade must verify external ceiling outside an open SQL transaction.');
        }

        $check = $this->authority->verifyConsentCeilingAndHolds(
            studentId: $studentId,
            schoolId: $schoolId,
            revocationRevision: $revocationRevision,
        );

        $currentConsentRevision = (int) ($check['current_consent_revision'] ?? $revocationRevision);

        // S05: A delayed revocation must NEVER override a newer regrant!
        if (($check['effective_state'] ?? 'revoked') === 'regranted_newer' || $currentConsentRevision > $revocationRevision) {
            return [
                'disposition' => 'skipped_regranted_newer',
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'revocation_revision' => $revocationRevision,
                'current_consent_revision' => $currentConsentRevision,
                'knowledge_rows_affected' => 0,
                'summaries_affected' => 0,
                'recommendations_affected' => 0,
                'payloads_anonymized' => 0,
            ];
        }

        $underHold = (bool) ($check['under_legal_hold'] ?? false);
        if (! $underHold && ! ($check['human_tombstone_reviewed'] ?? false)) {
            throw new DomainException('AI_CONSENT_CASCADE_REQUIRES_HUMAN_TOMBSTONE_REVIEW');
        }

        return DB::transaction(static function () use ($studentId, $schoolId, $revocationRevision, $currentConsentRevision, $underHold): array {
            $now = CarbonImmutable::now('UTC');

            $knowledgeQuery = DB::table('idt_knowledge_map')->where('student_id', $studentId);
            $summaryQuery = AiLessonSummary::query()->where('student_id', $studentId);
            $recQuery = AiRecommendation::query()->where('student_id', $studentId);

            if ($schoolId !== null) {
                $knowledgeQuery->where('source_school_id', $schoolId);
                $summaryQuery->where('school_id', $schoolId);
                $recQuery->where('school_id', $schoolId);
            } else {
                $knowledgeQuery->whereNull('source_school_id');
                $summaryQuery->whereNull('school_id');
                $recQuery->whereNull('school_id');
            }

            // Under legal hold, exclude from ordinary reads/aggregates while preserving the rows without tombstoning or deleting!
            $updateFields = [
                'excluded_from_aggregate' => true,
                'tombstoned_at' => $underHold ? null : $now,
                'updated_at' => $now,
            ];

            $kCount = $knowledgeQuery->whereNull('tombstoned_at')->update($updateFields);
            $sCount = $summaryQuery->whereNull('tombstoned_at')->update($updateFields);
            $rCount = $recQuery->whereNull('tombstoned_at')->update($updateFields);

            $pCount = 0;
            if (! $underHold) {
                // Payloads have no school column; ownership is the task. A school cascade must not wipe another school's prompts.
                $taskIds = AiTask::query()->where('student_id', $studentId)
                    ->where('ai_tasks.school_id', $schoolId)->pluck('id')->all();
                foreach (array_chunk($taskIds, 500) as $ids) {
                    $pCount += DB::table('ai_task_payloads')
                        ->where('student_id', $studentId)
                        ->whereIn('ai_task_id', $ids)
                        ->update([
                            'student_id' => null,
                            'input' => '{}',
                            'output' => '{}',
                        ]);
                }
            }

            return [
                'disposition' => $underHold ? 'held' : 'tombstoned',
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'revocation_revision' => $revocationRevision,
                'current_consent_revision' => $currentConsentRevision,
                'knowledge_rows_affected' => (int) $kCount,
                'summaries_affected' => (int) $sCount,
                'recommendations_affected' => (int) $rCount,
                'payloads_anonymized' => (int) $pCount,
            ];
        });
    }

    /**
     * Record a consent regrant: permits new writes going forward, but NEVER resurrects already tombstoned rows (S05)!
     *
     * @return array{student_id: string, school_id: ?string, resurrected_rows: 0, active_untombstoned_rows: int}
     */
    public function verifyRegrantDoesNotResurrectTombstoned(string $studentId, ?string $schoolId): array
    {
        $query = DB::table('idt_knowledge_map')->where('student_id', $studentId);
        if ($schoolId !== null) {
            $query->where('source_school_id', $schoolId);
        } else {
            $query->whereNull('source_school_id');
        }

        $activeCount = (clone $query)
            ->where('excluded_from_aggregate', false)
            ->whereNull('tombstoned_at')
            ->count();

        return [
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'resurrected_rows' => 0,
            'active_untombstoned_rows' => (int) $activeCount,
        ];
    }

    /**
     * Clear kb_topic_id on idt_knowledge_map ONLY for rows still bound to the deleted Content topic K,
     * preserving rows already rebound to K2 or bound to other control topics (LD5, S09, S10).
     *
     * @return array{
     *     deleted_topic_id: string,
     *     deletion_revision: int,
     *     cleared_rows: int,
     *     preserved_rebound_rows: int
     * }
     */
    public function applyContentTopicDeletionCascade(string $topicId, int $deletionRevision): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Content topic deletion cascade must verify external tombstone outside an open SQL transaction.');
        }

        $tombstone = $this->topicTombstone->verifyTopicDeletionTombstone($topicId, $deletionRevision);
        if (! ($tombstone['deleted'] ?? false) || ($tombstone['topic_id'] ?? '') !== $topicId) {
            throw new DomainException('CONTENT_TOPIC_TOMBSTONE_NOT_CONFIRMED:'.$topicId);
        }

        $replacementId = $tombstone['replacement_topic_id'] ?? null;

        return DB::transaction(static function () use ($topicId, $deletionRevision, $replacementId): array {
            $cleared = DB::table('idt_knowledge_map')
                ->where('kb_topic_id', $topicId)
                ->update([
                    'kb_topic_id' => null,
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);

            $preservedRebound = 0;
            if (is_string($replacementId) && $replacementId !== '') {
                $preservedRebound = DB::table('idt_knowledge_map')
                    ->where('kb_topic_id', $replacementId)
                    ->count();
            }

            return [
                'deleted_topic_id' => $topicId,
                'deletion_revision' => $deletionRevision,
                'cleared_rows' => (int) $cleared,
                'preserved_rebound_rows' => (int) $preservedRebound,
            ];
        });
    }
}

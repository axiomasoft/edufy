<?php

declare(strict_types=1);

namespace AiCore\Application\ParentProgress;

use AiCore\Contracts\ParentProgress\GuardianProgressAuthorityPort;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\KnowledgeMapEntry;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Delivers parent-authorized factual progress slices without whole-transcript leakage and without
 * treating ParentLink.consent_given as implicit personal-data/guardianship consent (I15).
 */
final readonly class ReadParentProgressFacts
{
    public function __construct(
        private TenantContext $tenant,
        private GuardianProgressAuthorityPort $authority,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{
     *     school_id: string,
     *     guardian_id: string,
     *     child_id: string,
     *     visibility_revision: int,
     *     slice_revision: string,
     *     observed_at: string,
     *     transcript_disclosed: false,
     *     facts: array{
     *         knowledge_entries: list<array<string, mixed>>,
     *         lesson_summaries: list<array<string, mixed>>
     *     },
     *     inferences: list<array<string, mixed>>,
     *     family_plan_proposal: array{
     *         status: 'proposal_only',
     *         persisted: false,
     *         steps: list<string>
     *     }
     * }
     */
    public function readSlice(
        string $guardianId,
        string $childId,
        string $schoolId,
        array $options = [],
    ): array {
        if ($guardianId === '' || $childId === '' || $schoolId === '') {
            throw new InvalidArgumentException('Parent progress read requires guardianId, childId, and explicit schoolId.');
        }

        $this->tenant->assertKey(new TenantKey('school', $schoolId));

        // Explicitly refuse ParentLink.consent_given, staff roles, or whole-transcript requests BEFORE any SQL read.
        if (($options['rely_on_parent_link_consent_given'] ?? false) === true) {
            throw new AuthorizationException('PARENT_LINK_CONSENT_GIVEN_IS_NOT_PERSONAL_DATA_OR_GUARDIAN_AUTHORITY');
        }
        if (in_array($options['actor_role'] ?? null, ['teacher', 'homeroom_teacher', 'school_admin'], true)) {
            throw new AuthorizationException('STAFF_ROLE_CANNOT_USE_PARENT_PROGRESS_PROTOCOL');
        }
        if (($options['include_raw_transcript'] ?? false) === true) {
            throw new AuthorizationException('PARENT_PROGRESS_FORBIDS_WHOLE_TRANSCRIPT_DISCLOSURE');
        }

        $preCheck = $this->authority->authorizeGuardianProgressRead(
            guardianId: $guardianId,
            childId: $childId,
            schoolId: $schoolId,
        );
        $this->assertAuthorized($preCheck);

        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Parent progress read must run outside an enclosing SQL transaction.');
        }

        [$knowledgeFacts, $summaryFacts, $inferences, $observedAt] = $db->transaction(
            function () use ($db, $childId, $schoolId): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $observedRaw = (string) $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                $observedAt = (new DateTimeImmutable($observedRaw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

                // Read ONLY school-scoped (source_school_id = $schoolId), active, non-tombstoned knowledge rows.
                // Never includes private (source_school_id IS NULL) or foreign school rows!
                $knowledgeRows = KnowledgeMapEntry::query()->useWritePdo()
                    ->where('student_id', $childId)
                    ->where('source_school_id', $schoolId)
                    ->where('excluded_from_aggregate', false)
                    ->whereNull('tombstoned_at')
                    ->orderBy('discipline_id')
                    ->orderBy('topic')
                    ->orderBy('id')
                    ->get();

                $knowledgeFacts = [];
                foreach ($knowledgeRows as $row) {
                    $knowledgeFacts[] = [
                        'id' => (string) $row->id,
                        'classification' => 'verified_fact',
                        'discipline_id' => (string) $row->discipline_id,
                        'topic' => (string) $row->topic,
                        'kb_topic_id' => $row->kb_topic_id !== null ? (string) $row->kb_topic_id : null,
                        'mastery' => (float) $row->mastery,
                        'sessions_count' => (int) $row->sessions_count,
                        'error_count' => (int) $row->error_count,
                        'freshness_at' => $row->last_practiced_at?->toIso8601String(),
                        'source_revision' => hash('sha256', $row->id.':'.$row->getRawOriginal('updated_at')),
                    ];
                }

                // Read ONLY school-scoped, parent-visible, published, non-tombstoned lesson summaries.
                $summaryRows = AiLessonSummary::query()->useWritePdo()
                    ->where('student_id', $childId)
                    ->where('school_id', $schoolId)
                    ->where('excluded_from_aggregate', false)
                    ->whereNull('tombstoned_at')
                    ->where('visibility_status', SummaryVisibility::Published)
                    ->orderBy('id')
                    ->get();

                $summaryFacts = [];
                foreach ($summaryRows as $sum) {
                    $summaryFacts[] = [
                        'id' => (string) $sum->id,
                        'classification' => 'verified_fact',
                        'lesson_id' => $sum->lesson_id,
                        'summary' => (string) $sum->summary,
                        'highlights' => $sum->highlights ?? [],
                        'published_at' => $sum->published_at?->toIso8601String(),
                        'source_revision' => hash('sha256', $sum->id.':'.$sum->getRawOriginal('updated_at')),
                    ];
                }

                // Read ONLY school-scoped, published recommendations as tentative inferences (explicitly separated from facts!).
                $recRows = AiRecommendation::query()->useWritePdo()
                    ->where('student_id', $childId)
                    ->where('school_id', $schoolId)
                    ->where('excluded_from_aggregate', false)
                    ->whereNull('tombstoned_at')
                    ->where('status', RecommendationStatus::Published)
                    ->orderBy('id')
                    ->get();

                $inferences = [];
                foreach ($recRows as $rec) {
                    $inferences[] = [
                        'id' => (string) $rec->id,
                        'classification' => 'tentative_inference',
                        'kind' => (string) $rec->kind,
                        'title' => (string) $rec->title,
                        'body' => (string) $rec->body,
                        'confidence' => $rec->confidence !== null ? (float) $rec->confidence : null,
                        'source_revision' => hash('sha256', $rec->id.':'.$rec->getRawOriginal('updated_at')),
                    ];
                }

                return [$knowledgeFacts, $summaryFacts, $inferences, $observedAt];
            },
        );

        // Re-verify guardian authority and visibility_revision after the SQL snapshot before disclosing any data!
        $postCheck = $this->authority->authorizeGuardianProgressRead(
            guardianId: $guardianId,
            childId: $childId,
            schoolId: $schoolId,
        );
        $this->assertAuthorized($postCheck);
        if ((int) ($postCheck['visibility_revision'] ?? -1) !== (int) ($preCheck['visibility_revision'] ?? -2)) {
            throw new AuthorizationException('PARENT_PROGRESS_VISIBILITY_REVISION_CHANGED_DURING_READ');
        }

        $steps = [
            'Обсудить с ребёнком текущие проверенные темы по школьной программе (10–15 минут без готовых ответов).',
            'Повторить один раздел из школьного учебного плана с опорой на вопросы для самопроверки.',
        ];
        if ($inferences !== []) {
            $steps[] = 'Обратить внимание на рекомендованную тему: '.$inferences[0]['title'].'.';
        }

        $sliceRevision = hash('sha256', (string) json_encode([
            'school_id' => $schoolId,
            'guardian_id' => $guardianId,
            'child_id' => $childId,
            'visibility_revision' => (int) $postCheck['visibility_revision'],
            'knowledge' => array_column($knowledgeFacts, 'source_revision'),
            'summaries' => array_column($summaryFacts, 'source_revision'),
            'inferences' => array_column($inferences, 'source_revision'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [
            'school_id' => $schoolId,
            'guardian_id' => $guardianId,
            'child_id' => $childId,
            'visibility_revision' => (int) $postCheck['visibility_revision'],
            'slice_revision' => $sliceRevision,
            'observed_at' => $observedAt,
            'transcript_disclosed' => false,
            'facts' => [
                'knowledge_entries' => $knowledgeFacts,
                'lesson_summaries' => $summaryFacts,
            ],
            'inferences' => $inferences,
            'family_plan_proposal' => [
                'status' => 'proposal_only',
                'persisted' => false,
                'steps' => $steps,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function assertAuthorized(array $decision): void
    {
        if (($decision['erasure_or_hold_blocked'] ?? false) === true) {
            throw new AuthorizationException('PARENT_PROGRESS_BLOCKED_BY_ERASURE_OR_HOLD');
        }
        if (($decision['personal_data_consent_granted'] ?? false) !== true) {
            throw new AuthorizationException('PARENT_PROGRESS_PERSONAL_DATA_CONSENT_REQUIRED');
        }
        if (($decision['allowed'] ?? false) !== true) {
            throw new AuthorizationException('PARENT_PROGRESS_GUARDIAN_AUTHORITY_DENIED:'.($decision['reason'] ?? 'denied'));
        }
    }
}

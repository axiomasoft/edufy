<?php

declare(strict_types=1);

use AiCore\Application\Lifecycle\ConsentCascadeDelivery;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Contracts\Lifecycle\ConsentCascadeAuthorityPort;
use AiCore\Contracts\Lifecycle\ContentTopicTombstonePort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable consent cascade and content topic tombstone adapters by default in AiCoreServiceProvider', function (): void {
    expect(fn () => app(ConsentCascadeDelivery::class)->applyConsentRevocationCascade('s1', 'sch-1', 1))
        ->toThrow(CapabilityUnavailable::class);
});

it('consent cascade anonymizes only payloads owned by the requested school', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(ConsentCascadeAuthorityPort::class, $witness);
    app(EnsureTaskPartitions::class)->execute();
    $student = (string) Str::uuid7();
    $school = (string) Str::uuid7();
    $other = (string) Str::uuid7();
    $payloads = [];
    $agent = AiAgent::factory()->create();
    foreach ([$school, $other, null] as $owner) {
        $key = $owner === null ? TenantKey::platform() : new TenantKey('school', $owner);
        $payloads[$owner ?? 'platform'] = app(TenantContext::class)->runFor($key, function () use ($owner, $student, $agent): AiTaskPayload {
            $task = AiTask::factory()->create(['agent_id' => $agent->id, 'school_id' => $owner, 'student_id' => $student]);

            return AiTaskPayload::factory()->create(['ai_task_id' => $task->id, 'student_id' => $student, 'input' => ['prompt' => $owner ?? 'platform'], 'output' => ['private' => true]]);
        });
    }
    $witness->consentCeilings[$student.'|'.$school] = ['effective_state' => 'revoked', 'current_consent_revision' => 7, 'under_legal_hold' => false, 'human_tombstone_reviewed' => true];
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($student, $school, $other, $payloads): void {
        $result = app(ConsentCascadeDelivery::class)->applyConsentRevocationCascade($student, $school, 7);
        expect($result['payloads_anonymized'])->toBe(1)
            ->and($payloads[$school]->refresh()->student_id)->toBeNull()->and($payloads[$school]->input)->toBe([])
            ->and($payloads[$other]->refresh()->student_id)->toBe($student)->and($payloads[$other]->input)->toBe(['prompt' => $other])
            ->and($payloads['platform']->refresh()->student_id)->toBe($student)->and($payloads['platform']->input)->toBe(['prompt' => 'platform']);
    });
    app(TenantContext::class)->clear();
});

it('executes PG16 consent revocation cascade (delayed revoke after regrant, legal hold exclusion, human-reviewed tombstone, payload anonymization) and selective content topic deletion cascade', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(ConsentCascadeAuthorityPort::class, $witness);
    app()->instance(ContentTopicTombstonePort::class, $witness);

    $service = app(ConsentCascadeDelivery::class);
    $schoolId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $disciplineId = (string) Str::uuid7();
    $topicDeleted = (string) Str::uuid7();
    $topicRebound = (string) Str::uuid7();
    $topicControl = (string) Str::uuid7();
    $now = CarbonImmutable::now('UTC');

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use (
        $service,
        $witness,
        $schoolId,
        $studentId,
        $disciplineId,
        $topicDeleted,
        $topicRebound,
        $topicControl,
        $now,
    ): void {
        $kDeletedId = (string) Str::uuid7();
        $kReboundId = (string) Str::uuid7();
        $kControlId = (string) Str::uuid7();

        DB::table('idt_knowledge_map')->insert([
            [
                'id' => $kDeletedId,
                'student_id' => $studentId,
                'discipline_id' => $disciplineId,
                'source_school_id' => $schoolId,
                'kb_topic_id' => $topicDeleted,
                'topic' => 'Удаляемая тема K',
                'mastery' => 0.70,
                'sessions_count' => 3,
                'error_count' => 1,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'last_practiced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $kReboundId,
                'student_id' => $studentId,
                'discipline_id' => $disciplineId,
                'source_school_id' => $schoolId,
                'kb_topic_id' => $topicRebound,
                'topic' => 'Перепривязанная тема K2',
                'mastery' => 0.80,
                'sessions_count' => 2,
                'error_count' => 0,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'last_practiced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $kControlId,
                'student_id' => $studentId,
                'discipline_id' => $disciplineId,
                'source_school_id' => $schoolId,
                'kb_topic_id' => $topicControl,
                'topic' => 'Контрольная тема K_other',
                'mastery' => 0.90,
                'sessions_count' => 4,
                'error_count' => 0,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'last_practiced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // S09 & S10: Content topic deletion clears kb_topic_id ONLY on K, leaving K2 and K_other untouched and preserving mastery/excluded_from_aggregate.
        $witness->topicTombstones[$topicDeleted] = [
            'deleted' => true,
            'topic_id' => $topicDeleted,
            'deletion_revision' => 5,
            'replacement_topic_id' => $topicRebound,
        ];

        $topicRes = $service->applyContentTopicDeletionCascade($topicDeleted, 5);
        expect($topicRes['cleared_rows'])->toBe(1)
            ->and($topicRes['preserved_rebound_rows'])->toBe(1)
            ->and(KnowledgeMapEntry::query()->findOrFail($kDeletedId)->kb_topic_id)->toBeNull()
            ->and(KnowledgeMapEntry::query()->findOrFail($kDeletedId)->mastery)->toBe(0.70)
            ->and(KnowledgeMapEntry::query()->findOrFail($kDeletedId)->excluded_from_aggregate)->toBeFalse()
            ->and(KnowledgeMapEntry::query()->findOrFail($kReboundId)->kb_topic_id)->toBe($topicRebound)
            ->and(KnowledgeMapEntry::query()->findOrFail($kControlId)->kb_topic_id)->toBe($topicControl);

        // Seed AiTask, AiTaskPayload, AiLessonSummary, AiRecommendation for consent cascade tests:
        app(EnsureTaskPartitions::class)->execute();
        $summaryId = (string) Str::uuid7();
        $recId = (string) Str::uuid7();

        $task = AiTask::factory()->create([
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'status' => AiTaskStatus::Completed->value,
            'confirm_required' => false,
            'estimate' => 0,
            'credits_cost' => 0,
            'finished_at' => $now,
        ]);
        $taskId = $task->id;

        $payload = AiTaskPayload::factory()->create([
            'ai_task_id' => $taskId,
            'student_id' => $studentId,
            'input' => ['prompt' => 'Персональный вопрос ученика'],
            'output' => ['reply' => 'Персональный ответ тьютора'],
            'created_at' => $now,
        ]);
        $payloadId = $payload->id;

        AiLessonSummary::query()->insert([
            'id' => $summaryId,
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'audience' => 'teacher',
            'summary' => 'Подтверждённое резюме урока',
            'ai_task_id' => $taskId,
            'visibility_status' => SummaryVisibility::Published->value,
            'excluded_from_aggregate' => false,
            'tombstoned_at' => null,
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        AiRecommendation::query()->insert([
            'id' => $recId,
            'school_id' => $schoolId,
            'student_id' => $studentId,
            'kind' => 'focus_topics',
            'title' => 'Рекомендация',
            'body' => 'Текст рекомендации',
            'evidence' => json_encode([], JSON_THROW_ON_ERROR),
            'ai_task_id' => $taskId,
            'status' => RecommendationStatus::Published->value,
            'is_premium' => false,
            'excluded_from_aggregate' => false,
            'tombstoned_at' => null,
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $ceilingKey = "{$studentId}|{$schoolId}";

        // S05: Delayed revoke with revision 3 after newer regrant at revision 4 is skipped!
        $witness->consentCeilings[$ceilingKey] = [
            'effective_state' => 'regranted_newer',
            'current_consent_revision' => 4,
            'under_legal_hold' => false,
            'human_tombstone_reviewed' => true,
        ];
        $skipped = $service->applyConsentRevocationCascade($studentId, $schoolId, 3);
        expect($skipped['disposition'])->toBe('skipped_regranted_newer')
            ->and(AiLessonSummary::query()->findOrFail($summaryId)->tombstoned_at)->toBeNull();

        // S06: Legal hold on revoke excludes from aggregate and ordinary reads without tombstoning or destroying evidence!
        $witness->consentCeilings[$ceilingKey] = [
            'effective_state' => 'revoked',
            'current_consent_revision' => 6,
            'under_legal_hold' => true,
            'human_tombstone_reviewed' => true,
        ];
        $held = $service->applyConsentRevocationCascade($studentId, $schoolId, 6);
        expect($held['disposition'])->toBe('held')
            ->and(AiLessonSummary::query()->findOrFail($summaryId)->excluded_from_aggregate)->toBeTrue()
            ->and(AiLessonSummary::query()->findOrFail($summaryId)->tombstoned_at)->toBeNull()
            ->and(AiTaskPayload::query()->findOrFail($payloadId)->student_id)->toBe($studentId);

        // S08: Release hold and apply full revocation + erasure cascade (including human-reviewed artifacts and payload anonymization).
        $witness->consentCeilings[$ceilingKey] = [
            'effective_state' => 'revoked',
            'current_consent_revision' => 7,
            'under_legal_hold' => false,
            'human_tombstone_reviewed' => true,
        ];
        $tombstoned = $service->applyConsentRevocationCascade($studentId, $schoolId, 7);
        expect($tombstoned['disposition'])->toBe('tombstoned')
            ->and($tombstoned['knowledge_rows_affected'])->toBe(3)
            ->and($tombstoned['summaries_affected'])->toBe(1)
            ->and($tombstoned['recommendations_affected'])->toBe(1)
            ->and($tombstoned['payloads_anonymized'])->toBe(1)
            ->and(AiLessonSummary::query()->findOrFail($summaryId)->tombstoned_at)->not->toBeNull()
            ->and(AiRecommendation::query()->findOrFail($recId)->tombstoned_at)->not->toBeNull()
            ->and(AiTaskPayload::query()->findOrFail($payloadId)->student_id)->toBeNull();

        // S05: Subsequent regrant never resurrects prior tombstoned rows!
        $regrantCheck = $service->verifyRegrantDoesNotResurrectTombstoned($studentId, $schoolId);
        expect($regrantCheck['resurrected_rows'])->toBe(0)
            ->and($regrantCheck['active_untombstoned_rows'])->toBe(0)
            ->and(AiLessonSummary::query()->findOrFail($summaryId)->tombstoned_at)->not->toBeNull()
            ->and(KnowledgeMapEntry::query()->findOrFail($kDeletedId)->tombstoned_at)->not->toBeNull();
    });
});

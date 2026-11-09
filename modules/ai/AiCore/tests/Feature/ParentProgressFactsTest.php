<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\ParentProgress\ReadParentProgressFacts;
use AiCore\Contracts\ParentProgress\GuardianProgressAuthorityPort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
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

it('binds fail-closed Unavailable guardian progress authority adapter by default in AiCoreServiceProvider', function (): void {
    $schoolId = (string) Str::uuid7();

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
        expect(fn () => app(ReadParentProgressFacts::class)->readSlice('p1', 's1', $schoolId))
            ->toThrow(CapabilityUnavailable::class);
    });
});

it('reads school-scoped factual progress slice from PG16 without leaking private/foreign rows or raw AiTaskPayload transcripts', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(GuardianProgressAuthorityPort::class, $witness);

    $service = app(ReadParentProgressFacts::class);
    $parentId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $schoolA = (string) Str::uuid7();
    $schoolB = (string) Str::uuid7();
    $mathDiscipline = (string) Str::uuid7();
    $now = CarbonImmutable::now('UTC');

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolA), function () use (
        $service,
        $witness,
        $parentId,
        $studentId,
        $schoolA,
        $schoolB,
        $mathDiscipline,
        $now,
    ): void {
        $witness->guardianAuthorities["{$parentId}|{$studentId}|{$schoolA}"] = [
            'allowed' => true,
            'reason' => null,
            'visibility_revision' => 5,
            'personal_data_consent_granted' => true,
            'erasure_or_hold_blocked' => false,
        ];

        app(EnsureTaskPartitions::class)->execute();
        $task = AiTask::factory()->create([
            'school_id' => $schoolA,
            'student_id' => $studentId,
            'status' => AiTaskStatus::Completed->value,
            'confirm_required' => false,
            'estimate' => 0,
            'credits_cost' => 0,
            'finished_at' => $now,
        ]);
        $taskId = $task->id;

        // Raw transcript in ai_task_payloads must NEVER be disclosed in parent progress slices!
        AiTaskPayload::factory()->create([
            'ai_task_id' => $taskId,
            'student_id' => $studentId,
            'input' => ['raw_transcript' => 'СЕКРЕТНЫЙ ТЕКСТ ПЕРЕПИСКИ УЧЕНИКА'],
            'output' => ['internal_reasoning' => 'СКРЫТЫЙ ЛОГ АГЕНТА'],
            'created_at' => $now,
        ]);

        // Authorized school A math knowledge row:
        DB::table('idt_knowledge_map')->insert([
            'id' => (string) Str::uuid7(),
            'student_id' => $studentId,
            'discipline_id' => $mathDiscipline,
            'source_school_id' => $schoolA,
            'topic' => 'Дроби и пропорции',
            'mastery' => 0.42,
            'sessions_count' => 4,
            'error_count' => 2,
            'excluded_from_aggregate' => false,
            'tombstoned_at' => null,
            'last_practiced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Private row (source_school_id = null) and foreign school B row:
        DB::table('idt_knowledge_map')->insert([
            [
                'id' => (string) Str::uuid7(),
                'student_id' => $studentId,
                'discipline_id' => $mathDiscipline,
                'source_school_id' => null,
                'topic' => 'Личный дневник B2C',
                'mastery' => 0.95,
                'sessions_count' => 2,
                'error_count' => 0,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'last_practiced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) Str::uuid7(),
                'student_id' => $studentId,
                'discipline_id' => $mathDiscipline,
                'source_school_id' => $schoolB,
                'topic' => 'Тема чужой школы B',
                'mastery' => 0.88,
                'sessions_count' => 3,
                'error_count' => 0,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'last_practiced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Published parent summary vs draft summary:
        AiLessonSummary::query()->insert([
            [
                'id' => (string) Str::uuid7(),
                'school_id' => $schoolA,
                'student_id' => $studentId,
                'audience' => 'parent',
                'summary' => 'Ученик уверенно сокращает дроби.',
                'ai_task_id' => $taskId,
                'visibility_status' => SummaryVisibility::Published->value,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'published_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) Str::uuid7(),
                'school_id' => $schoolA,
                'student_id' => $studentId,
                'audience' => 'parent',
                'summary' => 'Черновик учителя не для родителя.',
                'ai_task_id' => $taskId,
                'visibility_status' => SummaryVisibility::Draft->value,
                'excluded_from_aggregate' => false,
                'tombstoned_at' => null,
                'published_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Published recommendation (inference):
        AiRecommendation::query()->insert([
            'id' => (string) Str::uuid7(),
            'school_id' => $schoolA,
            'student_id' => $studentId,
            'kind' => 'focus_topics',
            'title' => 'Повторить приведение дробей к общему знаменателю',
            'body' => 'Рекомендуется решить 3 коротких примера.',
            'evidence' => json_encode(['topic' => 'Дроби и пропорции'], JSON_THROW_ON_ERROR),
            'confidence' => 0.86,
            'ai_task_id' => $taskId,
            'status' => RecommendationStatus::Published->value,
            'is_premium' => false,
            'excluded_from_aggregate' => false,
            'tombstoned_at' => null,
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $slice = $service->readSlice($parentId, $studentId, $schoolA);
        $serialized = json_encode($slice, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        expect($slice['visibility_revision'])->toBe(5)
            ->and($slice['transcript_disclosed'])->toBeFalse()
            ->and($slice['facts']['knowledge_entries'])->toHaveCount(1)
            ->and($slice['facts']['knowledge_entries'][0]['topic'])->toBe('Дроби и пропорции')
            ->and($slice['facts']['lesson_summaries'])->toHaveCount(1)
            ->and($slice['inferences'])->toHaveCount(1)
            ->and($slice['family_plan_proposal']['persisted'])->toBeFalse()
            ->and($serialized)->not->toContain('СЕКРЕТНЫЙ ТЕКСТ ПЕРЕПИСКИ УЧЕНИКА')
            ->and($serialized)->not->toContain('СКРЫТЫЙ ЛОГ АГЕНТА')
            ->and($serialized)->not->toContain('Личный дневник B2C')
            ->and($serialized)->not->toContain('Тема чужой школы B')
            ->and($serialized)->not->toContain('Черновик учителя');
    });
});

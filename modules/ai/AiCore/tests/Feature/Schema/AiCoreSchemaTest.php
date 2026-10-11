<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\TchReport;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('creates the seven AiCore wave tables with their database constraints', function (): void {
    foreach ([
        'ai_agents',
        'ai_tasks',
        'ai_task_payloads',
        'ai_lesson_summaries',
        'ai_recommendations',
        'tch_reports',
        'ai_crisis_events',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'ai_agents_autonomy_domain',
            'ai_tasks_status_domain',
            'ai_tasks_credit_account_xor',
            'ai_crisis_events_source_xor',
            'ai_crisis_events_review_verdict_domain',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(5);
    expect(Schema::hasColumn('ai_tasks', 'input'))->toBeFalse();
    expect(Schema::hasColumn('ai_tasks', 'output'))->toBeFalse();
    expect(Schema::hasColumn('ai_crisis_events', 'ai_session_id'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'source_type'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'source_id'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'source_ref'))->toBeTrue();
    expect(Schema::hasColumn('ai_crisis_events', 'ai_task_id'))->toBeTrue();
});

it('rolls back and reapplies the AiCore migration path', function (): void {
    $foreignFkRollbackPaths = [
        'modules/school/Analytics/database/migrations/2026_09_18_100400_create_jrn_parent_digest_table.php',
        'modules/school/Journal/database/migrations/2026_09_18_080700_add_ai_task_fk_to_journal_tables.php',
    ];
    $path = 'modules/ai/AiCore/database/migrations';

    foreach ($foreignFkRollbackPaths as $foreignPath) {
        expect(Artisan::call('migrate:rollback', ['--path' => $foreignPath, '--force' => true]))->toBe(0);
    }
    expect(Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]))->toBe(0);
    expect(Schema::hasTable('ai_tasks'))->toBeFalse();

    expect(Artisan::call('migrate', ['--path' => $path, '--force' => true]))->toBe(0);
    foreach (array_reverse($foreignFkRollbackPaths) as $foreignPath) {
        expect(Artisan::call('migrate', ['--path' => $foreignPath, '--force' => true]))->toBe(0);
    }
    expect(Schema::hasTable('ai_tasks'))->toBeTrue();
});

it('creates payload partitions through the horizon command idempotently', function (): void {
    $maintenance = app(EnsureTaskPartitions::class);
    $horizon = now('UTC')->addWeeks(EnsureTaskPartitions::HORIZON_WEEKS);
    $horizonStart = $horizon->copy()->startOfWeek();
    $partition = $maintenance->partitionName(start: $horizonStart->toImmutable());

    expect($maintenance->execute())->toBeGreaterThan(0);
    expect(DB::table('pg_class')->where('relname', $partition)->exists())->toBeTrue();

    $createdAgain = $maintenance->execute();
    expect($createdAgain)->toBe(0);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($horizon): void {
        AiTaskPayload::factory()->create([
            'id' => (string) Str::uuid7(),
            'ai_task_id' => AiTask::factory()->create()->id,
            'input' => ['probe' => true],
            'created_at' => $horizon,
        ]);
    });

    expect(DB::table('ai_task_payloads')->whereDate('created_at', $horizon->toDateString())->exists())->toBeTrue();
});

it('creates a payload partition for a frozen ISO week that is not the wall-clock week', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    $maintenance = app(EnsureTaskPartitions::class);
    $weekStart = CarbonImmutable::parse('2026-09-14 00:00:00', 'UTC');
    $partition = $maintenance->partitionName(start: $weekStart);

    expect($maintenance->execute())->toBeGreaterThan(0);
    expect(DB::table('pg_class')->where('relname', $partition)->exists())->toBeTrue();
});

it('rejects a second non-terminal ai_task for the same subject via the partial unique index', function (): void {
    $tenant = app(TenantContext::class);
    $agent = AiAgent::factory()->create(['code' => AgentCode::HomeworkCheck->value]);
    $subjectId = (string) Str::uuid7();

    $tenant->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => AgentCode::HomeworkCheck->value,
        'subject_type' => 'jrn_submissions',
        'subject_id' => $subjectId,
        'status' => AiTaskStatus::Running->value,
    ]));

    expect(fn () => $tenant->runFor(TenantKey::platform(), fn () => DB::transaction(fn () => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => AgentCode::HomeworkCheck->value,
        'subject_type' => 'jrn_submissions',
        'subject_id' => $subjectId,
        'status' => AiTaskStatus::Queued->value,
    ]))))->toThrow(UniqueConstraintViolationException::class);
});

it('rejects ai_tasks rows that charge credits without a credit account', function (): void {
    $agent = AiAgent::factory()->create();

    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'credits_cost' => 1,
        'credit_account_id' => null,
        'status' => AiTaskStatus::Completed->value,
    ])))->toThrow(QueryException::class);
});

it('keeps journal marks when an ai_task is deleted', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $teacher = User::factory()->create();
    $tenant = app(TenantContext::class);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $teacher): void {
        $task = AiTask::factory()->create(['school_id' => $school->id]);
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $group = ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create([
            'school_id' => $school->id,
            'class_id' => null,
            'group_id' => $group->id,
            'discipline_id' => Discipline::factory(),
        ]);
        $scale = GradeScale::factory()->create(['school_id' => $school->id]);
        $mark = Mark::factory()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'class_subject_id' => $subject->id,
            'scale_id' => $scale->id,
            'graded_by' => $teacher->id,
            'ai_task_id' => $task->id,
        ]);

        DB::connection()->getPdo()->prepare('DELETE FROM ai_tasks WHERE id = ?')->execute([$task->id]);

        expect(Mark::query()->whereKey($mark->id)->value('ai_task_id'))->toBeNull();
        expect(Mark::query()->whereKey($mark->id)->exists())->toBeTrue();
    });
});

it('exposes journal ai_task foreign keys with ON DELETE SET NULL', function (): void {
    $foreignKeys = collect(DB::select(<<<'SQL'
        SELECT c.conname, pg_get_constraintdef(c.oid) AS definition
        FROM pg_constraint c
        JOIN pg_class t ON t.oid = c.conrelid
        WHERE c.contype = 'f'
          AND t.relname IN ('jrn_marks', 'jrn_submissions', 'jrn_behavior_notes')
          AND c.conname LIKE '%ai_task_id%'
        SQL));

    expect($foreignKeys)->toHaveCount(3);
    foreach ($foreignKeys as $foreignKey) {
        expect($foreignKey->definition)->toContain('ON DELETE SET NULL');
    }
});

it('indexes the ai_crisis_events review queue and source reference lookup', function (): void {
    $indexes = collect(DB::select("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'ai_crisis_events'"))
        ->pluck('indexdef', 'indexname');

    expect($indexes->keys())->toContain('ai_crisis_events_unreviewed_idx', 'ai_crisis_events_source_ref_idx');
    expect($indexes['ai_crisis_events_unreviewed_idx'])->toContain('WHERE (reviewed_at IS NULL)');
});

it('isolates school-scoped AiCore rows by denormalized school_id', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $tenant = app(TenantContext::class);
    $student = User::factory()->create();
    $agent = AiAgent::factory()->create(['code' => AgentCode::LessonSummary->value]);
    $taskA = $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): string => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'school_id' => $schoolA->id,
    ])->id);
    $taskB = $tenant->runFor(new TenantKey('school', $schoolB->id), fn (): string => AiTask::factory()->create([
        'agent_id' => $agent->id,
        'agent_code' => $agent->code,
        'school_id' => $schoolB->id,
    ])->id);

    $tenant->runFor(new TenantKey('school', $schoolA->id), function () use ($schoolA, $student, $taskA): void {
        AiLessonSummary::factory()->create(['school_id' => $schoolA->id, 'student_id' => $student->id, 'ai_task_id' => $taskA]);
        AiRecommendation::factory()->create(['school_id' => $schoolA->id, 'student_id' => $student->id, 'ai_task_id' => $taskA]);
        TchReport::factory()->create(['school_id' => $schoolA->id]);
    });

    $tenant->runFor(new TenantKey('school', $schoolB->id), function () use ($schoolB, $student, $taskB): void {
        AiLessonSummary::factory()->create(['school_id' => $schoolB->id, 'student_id' => $student->id, 'ai_task_id' => $taskB]);
        AiRecommendation::factory()->create(['school_id' => $schoolB->id, 'student_id' => $student->id, 'ai_task_id' => $taskB]);
        TchReport::factory()->create(['school_id' => $schoolB->id]);
    });

    $tenant->runFor(new TenantKey('school', $schoolA->id), function () use ($taskA, $taskB): void {
        expect(AiTask::query()->pluck('id')->all())->toContain($taskA)->not->toContain($taskB);
        expect(AiLessonSummary::query()->count())->toBe(1);
        expect(AiRecommendation::query()->count())->toBe(1);
        expect(TchReport::query()->count())->toBe(1);
    });
});

it('marks nullable-school AiCore roots for explicit platform visibility', function (): void {
    foreach ([AiTask::class, AiLessonSummary::class, AiRecommendation::class] as $model) {
        expect((new $model)->allowsPlatformSchoolRows())->toBeTrue();
    }
});

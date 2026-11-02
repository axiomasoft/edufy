<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\RecommendationStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
use AiCore\Domain\Models\AiRecommendation;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('ai');
require dirname(__DIR__).'/Support/AiPolicy.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): array {
    AiPolicy::forSchool($input['school']);
    AiPolicy::forPlatform();

    if ($input['action'] === 'create') {
        // Synthetic owner dataset for current-viewer egress qualification, never model-generation evidence.
        $code = ($input['kind'] ?? 'summary') === 'recommendation' ? 'recommendations' : 'lesson_summary';
        $agent = AiAgent::query()->where('code', $code)->first() ?? AiAgent::factory()->create(['code' => $code]);
        $task = AiTask::factory()->create(['agent_id' => $agent->id, 'agent_code' => $code,
            'school_id' => $input['school'], 'student_id' => $input['student'], 'status' => AiTaskStatus::Completed]);
        $identity = [];
        if (isset($input['collision_with'])) {
            $original = AiLessonSummary::query()->whereKey($input['collision_with'])->where('student_id', $input['student'])->sole();
            if ($code !== 'recommendations' || $original->summary !== 'SYNTHETIC-PRIVATE-ARTIFACT-BODY') {
                throw new RuntimeException('Collision stimulus requires this run\'s exact synthetic summary.');
            }
            $identity = ['id' => $original->id];
        }
        // This native save runs the real PersonalArtifactWriter and its current Identity/Platform guards.
        $summary = $code === 'recommendations' ? AiRecommendation::query()->create($identity + [
            'school_id' => $input['school'], 'student_id' => $input['student'], 'ai_task_id' => $task->id,
            'kind' => 'study_method', 'title' => 'Synthetic recommendation', 'body' => 'SYNTHETIC-PRIVATE-ARTIFACT-BODY',
            'evidence' => [], 'status' => RecommendationStatus::Published, 'is_premium' => true, 'published_at' => now(),
        ]) : AiLessonSummary::query()->create(['school_id' => $input['school'], 'student_id' => $input['student'],
            'ai_task_id' => $task->id, 'audience' => $input['audience'] ?? 'student', 'summary' => 'SYNTHETIC-PRIVATE-ARTIFACT-BODY',
            'visibility_status' => SummaryVisibility::Published, 'published_at' => now()]);
    } elseif ($input['action'] === 'cleanup') {
        $model = ($input['kind'] ?? 'summary') === 'recommendation' ? AiRecommendation::class : AiLessonSummary::class;
        $artifact = $model::query()->whereKey($input['id'])->where('student_id', $input['student'])->firstOrFail();

        if (($artifact instanceof AiLessonSummary ? $artifact->summary : $artifact->body) !== 'SYNTHETIC-PRIVATE-ARTIFACT-BODY') {
            throw new RuntimeException('Only the exact synthetic fixture artifact may be cleaned.');
        }
        $taskId = $artifact->ai_task_id;
        // Fixture teardown only. This neither invokes erasure nor produces a production cleanup receipt.
        $artifact->delete();
        // AiTask is an immutable audit identity, not fixture payload. The isolated runner
        // drops its marked database after the run; no task-write guard is bypassed here.

        return ['cleaned' => true, 'retained_audit_task' => $taskId];
    } elseif ($input['action'] === 'assert_write_blocked') {
        $before = AiLessonSummary::query()->count();

        try {
            AiLessonSummary::query()->create(['school_id' => $input['school'], 'student_id' => $input['student'],
                'ai_task_id' => AiTask::query()->where('student_id', $input['student'])->firstOrFail()->id,
                'audience' => 'student', 'summary' => 'SYNTHETIC-MUST-NOT-PERSIST',
                'visibility_status' => SummaryVisibility::Published, 'published_at' => now()]);

            throw new RuntimeException('Erasure review did not block the native artifact writer');
        } catch (ValidationException) {
            return ['blocked' => true, 'unchanged' => $before === AiLessonSummary::query()->count(),
                'login' => DB::selectOne('SELECT session_user AS login')->login];
        }
    } else {
        $summary = ($input['kind'] ?? 'summary') === 'recommendation'
            ? AiRecommendation::query()->findOrFail($input['id']) : AiLessonSummary::query()->findOrFail($input['id']);

        if ($input['action'] === 'audience') {
            $summary->audience = $input['audience'];
        } elseif ($summary instanceof AiLessonSummary) {
            $summary->visibility_status = SummaryVisibility::Suppressed;
        } else {
            $summary->status = RecommendationStatus::Archived;
        }
        $summary->save();
    }

    return ['id' => $summary->id, 'login' => DB::selectOne('SELECT session_user AS login')->login];
});
echo json_encode($result, JSON_THROW_ON_ERROR);

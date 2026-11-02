<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiLessonSummary;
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
        $agent = AiAgent::query()->where('code', 'lesson_summary')->first() ?? AiAgent::factory()->create(['code' => 'lesson_summary']);
        $task = AiTask::factory()->create(['agent_id' => $agent->id, 'agent_code' => 'lesson_summary',
            'school_id' => $input['school'], 'student_id' => $input['student'], 'status' => AiTaskStatus::Completed]);
        // This native save runs the real PersonalArtifactWriter and its current Identity/Platform guards.
        $summary = AiLessonSummary::query()->create(['school_id' => $input['school'], 'student_id' => $input['student'],
            'ai_task_id' => $task->id, 'audience' => 'student', 'summary' => 'SYNTHETIC-PRIVATE-ARTIFACT-BODY',
            'visibility_status' => SummaryVisibility::Published, 'published_at' => now()]);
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
        $summary = AiLessonSummary::query()->findOrFail($input['id']);
        if ($input['action'] === 'audience') {
            $summary->audience = $input['audience'];
        } else {
            $summary->visibility_status = SummaryVisibility::Suppressed;
        }
        $summary->save();
    }

    return ['id' => $summary->id, 'login' => DB::selectOne('SELECT session_user AS login')->login];
});
echo json_encode($result, JSON_THROW_ON_ERROR);

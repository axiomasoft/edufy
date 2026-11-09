<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiTaskLifecycle write guard', function (): void {
    it('blocks direct eloquent status updates outside the FSM', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Running->value,
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(fn () => $task->update(['status' => AiTaskStatus::Completed->value]))
                ->toThrow(LogicException::class, 'ai-task-write-outside-named-edge'),
        );
    });

    it('blocks direct query builder status updates outside the FSM', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::AwaitingConfirmation->value,
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(fn () => DB::table('ai_tasks')->where('id', $task->id)->update(['status' => 'completed']))
                ->toThrow(LogicException::class, 'Прямой UPDATE status вне именованного ребра запрещён.'),
        );
    });
});

<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/interactive-support.php';

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

describe('AiCoreInvariants inv 69', function (): void {
    it('finds no closed media session without an ai_tasks row', function (): void {
        $school = SchoolRef::create();
        $student = UserRef::create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
            $task = AiTask::factory()->create(['school_id' => $school->id]);
            AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Ended,
                'realtime_media_mode' => 'audio_only',
                'started_at' => now(),
                'ended_at' => now(),
                'ai_task_id' => $task->id,
            ]);
        });
        expect(interactiveMediaSessionsWithoutTask([$school->id]))->toBe(0);
    });

    it('negative ritual: a closed media session without ai_task_id is a billing violation', function (): void {
        $school = SchoolRef::create();
        $student = UserRef::create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
            AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Ended,
                'realtime_media_mode' => 'audio_only',
                'started_at' => now(),
                'ended_at' => now(),
                'ai_task_id' => null,
            ]);
        });

        expect(interactiveMediaSessionsWithoutTask([$school->id]))->toBe(1)
            ->and(interactiveMediaSessionsWithoutTask([SchoolRef::create()->id]))->toBe(0)
            ->and(fn () => interactiveMediaSessionsWithoutTask([]))->toThrow(LogicException::class, 'empty discovery');
    });
});

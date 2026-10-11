<?php

declare(strict_types=1);

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/interactive-support.php';

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

describe('AiCoreInvariants inv 71', function (): void {
    it('allows only adjacent media-mode edges', function (): void {
        expect(interactiveLiveLadderViolations())->toBe([]);
        foreach (MediaModeMachine::topology() as $edge) {
            $delta = abs(RealtimeMediaMode::from($edge['from'])->rank() - RealtimeMediaMode::from($edge['to'])->rank());
            expect($delta)->toBe(1);
        }
    });

    it('negative ritual: a jump edge is rejected by the ladder and the state machine', function (): void {
        expect(interactiveLadderViolations(edges: [
            ['name' => 'media.jump_to_audio', 'from' => 'hybrid', 'to' => 'audio_only'],
        ]))->not->toBe([]);

        $school = School::factory()->create();
        $student = User::factory()->create();
        $sessionId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): string {
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Active,
                'realtime_media_mode' => RealtimeMediaMode::Hybrid,
                'started_at' => now(),
            ]);

            return $session->id;
        });

        expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => app(StateMachinePort::class)->fire(
            edge: 'media.jump_to_audio',
            subjectType: 'ai_session_media',
            subjectId: $sessionId,
        )))->toThrow(LogicException::class);
    });
});

<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\School;
use Social\Application\Resolvers\ActorResolver;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Detectors\AiTaskLinkedPostMetaDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

beforeEach(function (): void {
    $this->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 34', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(communicationsRunDetector(fn () => app(AiTaskLinkedPostMetaDetector::class)->postMetaIds()))->toBe([]);
    });

    it('detector returns rows with ai_task_id set on post meta', function (): void {
        $school = School::factory()->create();
        $taskId = communicationsRunForSchool(schoolId: $school->id, operation: function () use ($school): string {
            $agentId = DB::table('ai_agents')->value('id');

            return (string) AiTask::factory()->create([
                'agent_id' => $agentId,
                'agent_code' => 'homework_check',
                'school_id' => $school->id,
            ])->id;
        });
        $meta = communicationsRunForSchool(schoolId: $school->id, operation: fn () => PostMeta::factory()->create([
            'school_id' => $school->id,
            'ai_task_id' => $taskId,
        ]));
        expect(communicationsRunDetector(fn () => app(AiTaskLinkedPostMetaDetector::class)->postMetaIds()))->toBe([(string) $meta->id]);
    });

    it('negative ritual: AI agents cannot act as social actors', function (): void {
        expect(fn () => app(ActorResolver::class)->assertNotAiAgent(actorRole: 'ai_agent'))
            ->toThrow(InvalidArgumentException::class, 'AI agents cannot act as social actors');
    });
});

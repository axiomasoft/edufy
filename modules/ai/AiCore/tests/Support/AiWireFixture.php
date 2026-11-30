<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait AiWireFixture
{
    private string $school;

    private string $actor;

    private string $bearer;

    private object $principal;

    private function seedWire(): void
    {
        AiPolicy::forPlatform();
        CommerceEntitlements::bind();
        InteractiveWorld::bind();
        $this->seed(AiAgentsSeeder::class);
        app(EnsureTaskPartitions::class)->execute();
        $this->school = SchoolRef::create()->id;
        $this->actor = '01920000-0000-7000-8000-0000000000b1';
        $this->bearer = str_repeat('ai-owner-test-', 4);
        $this->principal = new class($this->actor) implements ActorPrincipal
        {
            public bool $allowed = true;

            public ?array $authorization = null;

            public array $contexts = [];

            public function __construct(public string $actor) {}

            public function accountId(?string $credential, ?string $schoolId, string $operation): string
            {
                $this->contexts[] = [$schoolId, $operation];
                if (DB::transactionLevel() !== 0) {
                    throw new \LogicException('Principal lookup ran under command locks.');
                }
                if (! $this->allowed || ! in_array($credential, ['actor-v1', 'actor-renewed'], true)) {
                    throw new WireException(ErrorCode::Forbidden);
                }
                if ($this->authorization !== null && ($schoolId !== $this->authorization['school_id']
                    || ! in_array($operation, $this->authorization['operations'], true))) {
                    throw new WireException(ErrorCode::Forbidden);
                }

                return $this->actor;
            }

            public function accountIdForRun(?string $credential, ?string $schoolId, string $runId, string $operation): string
            {
                if (($this->authorization['run_id'] ?? null) !== $runId) {
                    throw new WireException(ErrorCode::Forbidden);
                }

                return $this->accountId($credential, $schoolId, $operation);
            }
        };
        app()->instance(ActorPrincipal::class, $this->principal);
        config(['aicore.wire.credentials' => [['caller' => 'school', 'sha256' => hash('sha256', $this->bearer), 'testing' => true,
            'operations' => ['ai.runs.read', 'ai.runs.decide', 'ai.agents.read']]]]);
    }

    private function scope(callable $operation, ?string $school = null): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school ?? $this->school), $operation);
    }

    private function task(array $attributes = []): AiTask
    {
        $code = $attributes['agent_code'] ?? 'homework_check';
        $agent = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiAgent::query()->where('code', $code)->sole());

        return $this->scope(fn () => AiTask::factory()->create([
            'agent_id' => $agent->id, 'agent_code' => $code, 'school_id' => $this->school, 'initiated_by' => $this->actor,
            'confirm_required' => true, 'subject_type' => 'jrn_submissions', 'subject_id' => (string) Str::uuid7(),
            ...$attributes,
        ]));
    }

    private function wire(string $operation, array $payload, ?string $id = null, string $credential = 'actor-v1', ?array $scope = null, ?string $bearer = null): TestResponse
    {
        return $this->postJson('/internal/v1/'.str_replace('.', '/', $operation), [
            'operation_id' => $id ?? (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => $credential,
            'scope' => $scope ?? ['type' => 'school', 'owner' => 'ai', 'id' => $this->school, 'purpose' => $operation],
            'reason' => null, 'payload' => $payload,
        ], ['Authorization' => 'Bearer '.($bearer ?? $this->bearer)]);
    }

    private function decide(AiTask $task, string $decision = 'confirm', ?string $id = null, string $credential = 'actor-v1', ?string $reason = null): TestResponse
    {
        return $this->wire('runs.decide', ['task_id' => $task->id, 'decision' => $decision, 'actor_id' => $this->actor, 'reason' => $reason], $id, $credential);
    }
}

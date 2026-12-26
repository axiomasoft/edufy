<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;

final readonly class RunEventsHandlers
{
    public function __construct(private ActorPrincipal $principals, private TenantContext $tenant, private AgentTaskReader $reader) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $scope = RunScope::key($request);
        $p = $request->payload;
        if ($scope->type !== 'school') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $actor = $this->principals->accountIdForRun($request->actorCredential, $scope->id, $p['run_id'], 'ai.runs.events.read');

        return $this->tenant->runFor($scope, function () use ($scope, $p, $actor) {
            $task = AiTask::query()->where('ai_tasks.school_id', $scope->id)->where('initiated_by', $actor)->whereKey($p['task_id'])->first();
            if ($task === null || ! AiTaskPayload::query()->where('ai_task_id', $task->id)->where('input->run_id', $p['run_id'])->exists()) {
                throw new WireException(ErrorCode::NotFound);
            }
            $after = $p['after_seq'] ?? 0;
            if (isset($p['cursor']) && $p['cursor'] !== 'cursor:v1:seq:'.$after) {
                throw new WireException(ErrorCode::Invalid);
            }
            $status = $task->status->value;
            $events = [['type' => 'status', 'state' => 'queued', 'created_at' => $task->created_at->toIso8601ZuluString()]];
            if (in_array($status, ['completed', 'confirmed'], true)) {
                $output = $this->reader->output($task->id) ?? throw new WireException(ErrorCode::Forbidden);
                if (isset($output['text']) && is_string($output['text'])) {
                    $events[] = ['type' => 'text_delta', 'text' => $output['text']];
                }
                foreach ($output['tool_calls'] ?? [] as $call) {
                    if (is_string($call['tool'] ?? null) && (is_string($call['input'] ?? null) || is_array($call['input'] ?? null))) {
                        $events[] = ['type' => 'tool_call', 'tool' => $call['tool'],
                            'input' => is_array($call['input']) ? (object) $call['input'] : $call['input']];
                    }
                }
                $proof = AiRunExecution::query()->where('ai_run_executions.school_id', $scope->id)
                    ->where('task_id', $task->id)->value('provider_receipt');
                if ($proof !== null) {
                    $evidence = json_decode($proof, true, flags: JSON_THROW_ON_ERROR);
                    $events[] = ['type' => 'usage', 'input_tokens' => $task->tokens_in, 'output_tokens' => $task->tokens_out,
                        'verified' => true, 'provider_receipt_sha256' => $evidence['digest']];
                }
                $events[] = ['type' => 'completed', 'finish_reason' => 'stop'];
            } elseif (in_array($status, ['failed', 'rejected', 'cancelled'], true)) {
                $events[] = ['type' => 'failed', 'error_code' => $status, 'retryable' => false];
            }
            $page = [];
            $limit = $p['limit'] ?? 100;
            foreach (array_slice($events, $after, $limit) as $i => $event) {
                $page[] = $event + ['seq' => $after + $i + 1, 'created_at' => $task->updated_at->toIso8601ZuluString()];
            }
            $end = $after + count($page);

            return new HandlerResult(['result' => ['task_id' => $task->id, 'status' => $status, 'events' => $page,
                'next_cursor' => $end < count($events) ? 'cursor:v1:seq:'.$end : null]]);
        });
    }
}

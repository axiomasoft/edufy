<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\ConfirmRunAdmission;
use AiCore\Application\Run\RunTerminationGuard;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use WeakMap;

final readonly class RunsHandlers
{
    /** @var WeakMap<OperationRequest, array{actor: string, confirmation: ?ConfirmRunAdmission}> */
    private WeakMap $admissions;

    public function __construct(
        private TenantContext $tenant,
        private ActorPrincipal $principals,
        private AgentTaskReader $reader,
        private ConfirmAgentRun $confirmation,
        private CancelAgentRun $cancellation,
    ) {
        $this->admissions = new WeakMap;
    }

    public function read(OperationRequest $request): HandlerResult
    {
        $key = RunScope::key($request);
        $actor = $this->principals->accountId($request->actorCredential, $key->id, $request->operation->id);

        return $this->tenant->runFor($key, function () use ($request, $actor): HandlerResult {
            $runs = [];
            $include = $request->payload['include'];
            // Authorize the whole batch before disclosing any result or requesting consent/entitlement facts.
            $tasks = $this->tasks($request->payload['task_ids'], $actor);
            $provenanceIndexes = [];
            foreach ($tasks as $index => $task) {
                $flags = in_array('flags', $include, true);
                $output = in_array('output', $include, true) || in_array('provenance', $include, true)
                    ? $this->reader->output($task->id) : null;
                // Provenance cannot bypass the existing paid-output and current-consent disclosure boundary.
                if ($output !== null && in_array('provenance', $include, true)) {
                    $provenanceIndexes[] = $index;
                }
                $runs[] = [
                    'task_id' => $task->id,
                    'status' => $task->status->value,
                    'awaiting_confirmation' => $flags && $task->status === AiTaskStatus::AwaitingConfirmation,
                    'cancellable' => $flags && $this->reader->isCancellable($task->id),
                    'attested' => $flags && $this->reader->isAttested($task->id),
                    'output' => in_array('output', $include, true) ? $output : null,
                    'provenance' => null,
                ];
            }
            if ($provenanceIndexes !== []) {
                $inputs = $this->latestInputs(array_map(static fn (int $index): string => $tasks[$index]->id, $provenanceIndexes));
                foreach ($provenanceIndexes as $index) {
                    $task = $tasks[$index];
                    $input = $inputs[strtolower($task->id)] ?? null;
                    $input = is_string($input) ? json_decode($input, true, flags: JSON_THROW_ON_ERROR) : $input;
                    $prompt = is_array($input) ? ($input['prompt'] ?? null) : null;
                    $runs[$index]['provenance'] = [
                        'agent_code' => $task->agent_code,
                        'prompt_hash' => is_string($prompt) ? hash('sha256', $prompt) : null,
                        'summary' => ['agent_code' => $task->agent_code, 'model' => $task->model],
                    ];
                }
            }

            return new HandlerResult(['runs' => $runs]);
        });
    }

    /** Current canonical actor and consent, before SQL command locks; required again for every replay. */
    public function authorizeDecide(OperationRequest $request): string
    {
        $key = RunScope::key($request);
        $actor = $this->principals->accountId($request->actorCredential, $key->id, $request->operation->id);
        if (($request->payload['actor_id'] ?? null) !== $actor) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->payload['decision'] === 'reject' && trim($request->payload['reason'] ?? '') === '') {
            throw new WireException(ErrorCode::Invalid);
        }

        return $this->tenant->runFor($key, function () use ($request, $actor): string {
            $task = $this->task($request->payload['task_id'], $actor);
            try {
                $admission = $request->payload['decision'] === 'confirm'
                    ? ConfirmRunAdmission::prepare($task, $actor, $this->confirmation) : null;
            } catch (ValidationException) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $this->admissions[$request] = ['actor' => $actor, 'confirmation' => $admission];

            return $this->binding($request, $actor);
        });
    }

    /** Recheck local object/tenant authority under the registry transaction, including stored outcomes. */
    public function revalidateDecide(OperationRequest $request): string
    {
        return $this->tenant->runFor(RunScope::key($request), function () use ($request): string {
            $admission = $this->admissions[$request] ?? throw new WireException(ErrorCode::Forbidden);
            $task = $this->task($request->payload['task_id'], $admission['actor'], lock: true);
            try {
                $admission['confirmation']?->assertCurrent($task, $admission['actor']);
            } catch (ValidationException) {
                throw new WireException(ErrorCode::Forbidden);
            }

            return $this->binding($request, $admission['actor']);
        });
    }

    public function decide(OperationRequest $request): HandlerResult
    {
        return $this->tenant->runFor(RunScope::key($request), function () use ($request): HandlerResult {
            $admission = $this->admissions[$request] ?? throw new WireException(ErrorCode::Forbidden);
            $task = $this->task($request->payload['task_id'], $admission['actor'], lock: true);
            $decision = $request->payload['decision'];
            $edge = match ($decision) {
                'confirm' => 'task.complete', 'reject' => 'task.reject', 'cancel' => 'task.cancel',
            };
            $blocked = app(RunTerminationGuard::class)->blockReason($task->toArray(), $edge);
            if ($blocked !== null) {
                throw new WireException(ErrorCode::Unavailable, outcome: Outcome::Unknown);
            }
            try {
                match ($decision) {
                    'confirm' => $this->confirmation->confirm($task->id, $admission['actor'], $admission['confirmation']),
                    'reject' => $this->confirmation->reject($task->id, $admission['actor'], $request->payload['reason']),
                    'cancel' => $this->cancellation->execute($task->id, $admission['actor']),
                };
            } catch (ValidationException) {
                throw new WireException(ErrorCode::Conflict);
            }

            return new HandlerResult(['task_id' => $task->id, 'status' => $task->refresh()->status->value]);
        });
    }

    /**
     * @param  list<mixed>  $ids
     * @return list<AiTask>
     */
    private function tasks(array $ids, string $actor): array
    {
        foreach ($ids as $id) {
            if (! is_string($id)) {
                $tasks = [];
                foreach ($ids as $one) {
                    if (! is_string($one)) {
                        throw new \TypeError('Ai task id must be a string.');
                    }
                    $tasks[] = $this->task($one, $actor);
                }

                return $tasks;
            }
        }
        $byId = [];
        foreach (AiTask::query()->whereIn('id', $ids)->get() as $task) {
            $byId[strtolower($task->id)] = $task;
        }
        $tasks = [];
        foreach ($ids as $id) {
            $task = $byId[strtolower($id)] ?? null;
            if (! $task instanceof AiTask) {
                throw new WireException(ErrorCode::NotFound);
            }
            if ($task->initiated_by !== $actor) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $tasks[] = $task;
        }

        return $tasks;
    }

    /**
     * Latest payload input per task. (ai_task_id, created_at) is unique, so this matches per-task ORDER BY created_at DESC LIMIT 1.
     *
     * @param  list<string>  $taskIds
     * @return array<string, mixed>
     */
    private function latestInputs(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $rows = DB::table('ai_task_payloads')
            ->select('ai_task_id', 'input')->distinct('ai_task_id')
            ->whereIn('ai_task_id', $taskIds)
            ->orderBy('ai_task_id')->orderByDesc('created_at')->get();
        $inputs = [];
        foreach ($rows as $row) {
            $inputs[strtolower((string) $row->ai_task_id)] = $row->input;
        }

        return $inputs;
    }

    private function task(string $id, string $actor, bool $lock = false): AiTask
    {
        $query = AiTask::query()->whereKey($id);
        $task = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($task === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        if ($task->initiated_by !== $actor) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $task;
    }

    private function binding(OperationRequest $request, string $actor): string
    {
        return 'ai.run:'.$request->caller->service.':'.$actor;
    }
}

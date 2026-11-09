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
            $tasks = [];
            foreach ($request->payload['task_ids'] as $id) {
                $tasks[] = $this->task($id, $actor);
            }
            foreach ($tasks as $task) {
                $flags = in_array('flags', $include, true);
                $output = in_array('output', $include, true) || in_array('provenance', $include, true)
                    ? $this->reader->output($task->id) : null;
                $provenance = null;
                // Provenance cannot bypass the existing paid-output and current-consent disclosure boundary.
                if ($output !== null && in_array('provenance', $include, true)) {
                    $input = DB::table('ai_task_payloads')->where('ai_task_id', $task->id)->orderByDesc('created_at')->value('input');
                    $input = is_string($input) ? json_decode($input, true, flags: JSON_THROW_ON_ERROR) : $input;
                    $prompt = is_array($input) ? ($input['prompt'] ?? null) : null;
                    $provenance = [
                        'agent_code' => $task->agent_code,
                        'prompt_hash' => is_string($prompt) ? hash('sha256', $prompt) : null,
                        'summary' => ['agent_code' => $task->agent_code, 'model' => $task->model],
                    ];
                }
                $runs[] = [
                    'task_id' => $task->id,
                    'status' => $task->status->value,
                    'awaiting_confirmation' => $flags && $task->status === AiTaskStatus::AwaitingConfirmation,
                    'cancellable' => $flags && $this->reader->isCancellable($task->id),
                    'attested' => $flags && $this->reader->isAttested($task->id),
                    'output' => in_array('output', $include, true) ? $output : null,
                    'provenance' => $provenance,
                ];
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

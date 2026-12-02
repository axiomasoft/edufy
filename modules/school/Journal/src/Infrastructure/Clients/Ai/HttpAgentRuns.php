<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Clients\Ai;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Journal\Application\Ports\Ai\AgentRunCancellation;
use Journal\Application\Ports\Ai\AgentRunHandle;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;

/**
 * One consumer-owned intent over the consolidated AI operations. The caller must persist the operation ID and input
 * before sending a command, and supply the same context on retry/reconciliation. No IDs, credentials or retries are
 * manufactured here. Default bindings await request-bound AI-audience credentials: school credentials are single-audience,
 * and Identity's exchange requires an Identity login session. A saved actor ID is never a credential.
 */
final readonly class HttpAgentRuns implements AgentRunCancellation, AgentRunner, AgentTaskReader, TaskConfirmation
{
    public function __construct(private WireClient $client, private CallContext $context, private ?TenantContext $tenant = null) {}

    public function run(AgentRunRequest $request): AgentRunHandle
    {
        $capability = 'school.ai.agent_runner.run';
        if ($request->schoolId !== ($this->context->scope['id'] ?? null)
            || ($request->operationId !== null && $request->operationId !== $this->context->operationId)) {
            throw $this->unavailable($capability, 'forbidden:not_applied');
        }
        $reply = $this->call('runs.request', ['request' => [
            'agent_code' => $request->agentCode,
            'school_id' => $request->schoolId,
            'input' => $request->input,
            'subject_type' => $request->subjectType,
            'subject_id' => $request->subjectId,
            'student_id' => $request->studentId,
            'initiated_by' => $request->initiatedBy,
            'credit_account_id' => $request->creditAccountId,
            'external_session_id' => $request->externalSessionId,
            'estimate' => $request->estimate,
        ]], $capability);
        $handle = $reply->data['result'] ?? null;
        if (! $reply->pending() || ! is_array($handle) || ! self::uuid($handle['task_id'] ?? null)
            || ! is_string($handle['status'] ?? null) || $handle['status'] === '') {
            throw $this->unavailable($capability, 'contract_violation:unknown');
        }

        return new AgentRunHandle($handle['task_id'], $handle['status'], $handle['reused'] ?? false);
    }

    public function status(string $taskId): string
    {
        return $this->read($taskId, 'status', 'status')['status'];
    }

    public function output(string $taskId): ?array
    {
        return $this->read($taskId, 'output', 'output')['output'];
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        return $this->read($taskId, 'flags', 'isAwaitingConfirmation')['awaiting_confirmation'];
    }

    public function isAttested(string $taskId): bool
    {
        return $this->read($taskId, 'flags', 'isAttested')['attested'];
    }

    public function isCancellable(string $taskId): bool
    {
        return $this->read($taskId, 'flags', 'isCancellable')['cancellable'];
    }

    public function confirm(string $taskId, string $actorId, ?string $operationId = null): void
    {
        $this->decide($taskId, $actorId, 'confirm', null, 'school.ai.task_confirmation.confirm', $operationId);
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        $capability = 'school.ai.task_confirmation.reject';
        if (trim($reason) === '') {
            throw $this->unavailable($capability, 'invalid:not_applied');
        }
        $this->decide($taskId, $actorId, 'reject', $reason, $capability);
    }

    public function cancel(string $taskId, ?string $actorId = null): void
    {
        $this->decide($taskId, $actorId, 'cancel', null, 'school.ai.agent_run_cancellation.cancel');
    }

    /** @return array<string, mixed> */
    private function read(string $taskId, string $include, string $method): array
    {
        $capability = 'school.ai.agent_task_reader.'.$method;
        $reply = $this->call('runs.read', ['task_ids' => [$taskId], 'include' => [$include]], $capability);
        $runs = $reply->data['runs'] ?? null;
        if ($reply->pending() || ! is_array($runs) || count($runs) !== 1 || ($runs[0]['task_id'] ?? null) !== $taskId) {
            throw $this->unavailable($capability, 'contract_violation:unknown');
        }

        return $runs[0];
    }

    private function decide(string $taskId, ?string $actorId, string $decision, ?string $reason, string $capability, ?string $operationId = null): void
    {
        if (! self::uuid($actorId)) {
            throw $this->unavailable($capability, 'forbidden:not_applied');
        }
        $reply = $this->call('runs.decide', [
            'task_id' => $taskId, 'decision' => $decision, 'actor_id' => $actorId, 'reason' => $reason,
        ], $capability, $operationId);
        $expected = match ($decision) {
            'confirm' => 'completed', 'reject' => 'rejected', 'cancel' => 'cancelled',
        };
        if ($reply->pending() || ($reply->data['task_id'] ?? null) !== $taskId || ($reply->data['status'] ?? null) !== $expected) {
            throw $this->unavailable($capability, 'contract_violation:unknown');
        }
    }

    /** @param array<string, mixed> $payload */
    private function call(string $purpose, array $payload, string $capability, ?string $operationId = null): WireResult
    {
        $scope = $this->context->scope;
        if ($this->tenant !== null) {
            $key = $this->tenant->key();
            if ($key->type !== 'school' || ($scope['id'] ?? null) !== $key->id) {
                throw $this->unavailable($capability, 'forbidden:not_applied');
            }
        }
        if (($scope['type'] ?? null) !== 'school' || ($scope['owner'] ?? null) !== 'ai'
            || ! self::uuid($scope['id'] ?? null) || ($scope['purpose'] ?? null) !== $purpose
            || $this->context->actorCredential === null || trim($this->context->actorCredential) === '') {
            throw $this->unavailable($capability, 'forbidden:not_applied');
        }
        $context = $operationId === null ? $this->context : $this->context->withOperationId($operationId);
        $reply = $this->client->call('ai.'.$purpose, $payload, $context);
        if (! $reply->ok()) {
            throw $this->unavailable($capability, $reply->error->value.':'.$reply->outcome->value);
        }

        return $reply;
    }

    private static function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1;
    }

    private function unavailable(string $capability, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable($capability, 'ai', 'wire:'.$reason);
    }
}

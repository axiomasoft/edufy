<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\Ai;

use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Scalar owner answers only; status never substitutes for capture, consent or attestation. */
final readonly class HttpAgentTaskReader implements AgentTaskReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function status(string $taskId): string
    {
        $status = $this->read('ai.runs.status', $taskId);
        if (! is_string($status)) {
            throw new CapabilityUnavailable('ai.runs.status', 'ai', 'wire:contract_violation');
        }

        return $status;
    }

    public function output(string $taskId): ?array
    {
        // Frozen wire result is array|null; Content needs an associative output. No mapping is adopted (Q19).
        throw new CapabilityUnavailable('content.ai.agent_task_reader.output', 'ai', 'pending:content.ai.agent_task_reader.output:incompatible_output_contract');
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        return $this->boolean('ai.agent_task_reader.is_awaiting_confirmation', $taskId);
    }

    public function isAttested(string $taskId): bool
    {
        return $this->boolean('ai.agent_task_reader.is_attested', $taskId);
    }

    public function isCancellable(string $taskId): bool
    {
        return $this->boolean('ai.agent_task_reader.is_cancellable', $taskId);
    }

    private function boolean(string $operation, string $taskId): bool
    {
        $answer = $this->read($operation, $taskId);
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable($operation, 'ai', 'wire:contract_violation');
        }

        return $answer;
    }

    private function read(string $operation, string $taskId): mixed
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw new LogicException('AI task reads require the current school scope.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('AI task IO requires no caller transaction.');
        }
        $result = $this->client->call($operation, ['task_id' => $taskId], new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'ai', 'id' => $scope->id, 'purpose' => substr($operation, strlen('ai.'))],
        ));
        if (! $result->ok() || $result->pending() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw new CapabilityUnavailable($operation, 'ai', 'wire:'.($result->error?->value ?? 'incomplete_reply').':'.$result->outcome->value);
        }

        return $result->data['result'];
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\Ai;

use ContentStudio\Application\Ports\Ai\AgentRunHandle;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentRunRequest;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Prepared consumer of the consolidated AI contracts; production bindings await readiness and durable orchestration.
 * The caller persists a command's input and operation ID before IO and supplies the same context for reconciliation.
 * Contexts carry the current actor credential and the exact operation purpose; this client creates no IDs or retries.
 */
final readonly class HttpAgentRuns implements AgentRunner, AgentTaskReader, ProductionProvenance
{
    public function __construct(private WireClient $client, private TenantContext $tenant, private CallContext $context) {}

    public function run(AgentRunRequest $request): AgentRunHandle
    {
        $capability = 'content.ai.agent_runner.run';
        if ($request->schoolId !== ($this->context->scope['id'] ?? null)) {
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
        return $this->runs([$taskId], 'status', 'content.ai.agent_task_reader.status')[$taskId]['status'];
    }

    public function output(string $taskId): ?array
    {
        return $this->runs([$taskId], 'output', 'content.ai.agent_task_reader.output')[$taskId]['output'];
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        return $this->runs([$taskId], 'flags', 'content.ai.agent_task_reader.isAwaitingConfirmation')[$taskId]['awaiting_confirmation'];
    }

    public function isAttested(string $taskId): bool
    {
        return $this->runs([$taskId], 'flags', 'content.ai.agent_task_reader.isAttested')[$taskId]['attested'];
    }

    public function isCancellable(string $taskId): bool
    {
        return $this->runs([$taskId], 'flags', 'content.ai.agent_task_reader.isCancellable')[$taskId]['cancellable'];
    }

    public function agentCreditPrice(string $agentCode): ?string
    {
        $capability = 'content.ai.production_provenance.agentCreditPrice';
        $reply = $this->call('agents.read', ['agent_codes' => [$agentCode]], $capability);
        $agents = $reply->data['agents'] ?? null;
        if ($reply->pending() || ! is_array($agents) || count($agents) !== 1 || ($agents[0]['agent_code'] ?? null) !== $agentCode) {
            throw $this->unavailable($capability, 'contract_violation:unknown');
        }

        return $agents[0]['credit_price'];
    }

    public function taskSummaries(array $taskIds): array
    {
        $capability = 'content.ai.production_provenance.taskSummaries';
        $summaries = [];
        foreach ($this->runs($taskIds, 'provenance', $capability) as $id => $run) {
            if ($run['provenance'] === null) {
                throw $this->unavailable($capability, 'unavailable:unknown');
            }
            $summaries[$id] = $run['provenance']['summary'];
        }

        return $summaries;
    }

    public function promptHashes(array $taskIds): array
    {
        $capability = 'content.ai.production_provenance.promptHashes';
        $hashes = [];
        foreach ($this->runs($taskIds, 'provenance', $capability) as $id => $run) {
            if ($run['provenance'] === null || $run['provenance']['prompt_hash'] === null) {
                throw $this->unavailable($capability, 'unavailable:unknown');
            }
            $hashes[$id] = $run['provenance']['prompt_hash'];
        }

        return $hashes;
    }

    /** @return array<string, array<string, mixed>> */
    private function runs(array $taskIds, string $include, string $capability): array
    {
        foreach ($taskIds as $id) {
            if (! self::uuid($id)) {
                throw $this->unavailable($capability, 'invalid:not_applied');
            }
        }
        $runs = [];
        foreach (array_chunk(array_values(array_unique($taskIds)), 100) as $ids) {
            $reply = $this->call('runs.read', ['task_ids' => $ids, 'include' => [$include]], $capability);
            $rows = $reply->data['runs'] ?? null;
            if ($reply->pending() || ! is_array($rows) || count($rows) !== count($ids)) {
                throw $this->unavailable($capability, 'contract_violation:unknown');
            }
            foreach ($rows as $row) {
                $id = $row['task_id'];
                if (! in_array($id, $ids, true) || isset($runs[$id])
                    || ($row['provenance'] !== null && $row['provenance']['agent_code'] !== $row['provenance']['summary']['agent_code'])) {
                    throw $this->unavailable($capability, 'contract_violation:unknown');
                }
                $runs[$id] = $row;
            }
        }

        return $runs;
    }

    /** @param array<string, mixed> $payload */
    private function call(string $purpose, array $payload, string $capability): WireResult
    {
        $key = $this->tenant->key();
        $scope = $this->context->scope;
        if ($key->type !== 'school' || ($scope['type'] ?? null) !== 'school' || ($scope['owner'] ?? null) !== 'ai'
            || ($scope['id'] ?? null) !== $key->id || ($scope['purpose'] ?? null) !== $purpose
            || ($purpose !== 'agents.read' && ($this->context->actorCredential === null || trim($this->context->actorCredential) === ''))) {
            throw $this->unavailable($capability, 'forbidden:not_applied');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('AI IO requires no caller transaction.');
        }
        $reply = $this->client->call('ai.'.$purpose, $payload, $this->context);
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

<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use Closure;
use Throwable;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResumableOfficeExecutor;
use Vaulter\Ai\Core\Data\CallContext as AiCallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeRun;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\Runs;

interface RunLeaseRenewer
{
    public function renew(AiCallContext $context, string $runId, string $leaseToken, int $leaseSeconds): bool;
}

final readonly class EdufyResumableOfficeExecutor implements ResumableOfficeExecutor
{
    public const string KEY = 'edufy-controllm';

    private const int DEFAULT_LEASE_SECONDS = 90;

    private const int DEFAULT_LEASE_SAFETY_MARGIN_SECONDS = 10;

    private Closure $portFactory;

    /**
     * @param  callable(AiCallContext, TurnAttemptIdentity): LlmPort  $portFactory
     * @param  (Closure(): int)|null  $nowEpochProvider
     */
    public function __construct(
        private Runs $runs,
        private HostPolicy $policy,
        private RunStateReducer $stateReducer,
        private Office $office,
        private StepCommitCoordinator $commits,
        callable $portFactory,
        private VaulterAiTurnAttemptStore $turnAttempts,
        private RunDelegationRevoker $delegationRevoker,
        private OfficeRunDispatcher $dispatcher,
        private ?RunLeaseRenewer $leaseRenewer = null,
        private ?Closure $nowEpochProvider = null,
        private int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        private int $leaseSafetyMarginSeconds = self::DEFAULT_LEASE_SAFETY_MARGIN_SECONDS,
    ) {
        $this->portFactory = $portFactory(...);
    }

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(AiCallContext $context, array $payload): void
    {
        $this->dispatchHttp($context, $payload);
    }

    public function dispatchHttp(AiCallContext $context, array $payload): OfficeRun
    {
        $credential = $context->attributes['actor_credential'] ?? '';
        $source = $payload['source_event_id'] ?? null;
        if (! is_string($credential) || $credential === '' || ! is_string($source) || $source === '') {
            throw OfficeException::authenticationRequired();
        }
        // Persist only model inputs. The live credential belongs to the HTTP frame.
        $run = isset($payload['run_id'])
            ? $this->runs->find($context, $payload['run_id'])
            : $this->runs->createOrFind($context, self::KEY, $source, $context->policyRevision, [
                'executor' => self::KEY, 'profile' => $context->profile,
                'messages' => $payload['messages'] ?? [['role' => 'user', 'content' => $payload['prompt'] ?? '']],
                'tools' => $payload['tools'] ?? [],
            ]);
        if ($run === null || $run->sourceEventId !== $source) {
            throw OfficeException::resourceUnavailable();
        }
        if (! in_array($run->state, ['completed', 'rejected', 'cancelled'], true)) {
            $this->dispatcher->dispatch($context, $run, $credential);
        }

        return $run;
    }

    public function executeRun(AiCallContext $context, string $runId): OfficeRun
    {
        $run = $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable();
        if (in_array($run->state, ['completed', 'rejected', 'cancelled'], true)) {
            return $run;
        }
        if (($run->input['executor'] ?? self::KEY) !== self::KEY) {
            throw OfficeException::preconditionFailed();
        }

        $lease = $this->runs->claimLease($context, $runId, $this->leaseSeconds);
        if ($lease === null) {
            return $this->runs->find($context, $runId) ?? $run;
        }

        $leaseDeadlineEpoch = $this->nowEpoch() + $this->leaseSeconds;
        $leaseLost = false;

        try {

            $profile = $this->policy->profile($context);
            if (
                ($run->input['profile'] ?? $profile->name) !== $profile->name
                || $run->profileRevision !== $profile->revision
            ) {
                throw OfficeException::preconditionFailed();
            }

            if (self::isRevokedEntitlement($profile)) {
                $this->revokeRunDelegation($context, $runId, 'entitlement_revoked');
                $this->runs->recordStep(
                    context: $context,
                    runId: $runId,
                    operation: OfficeOperation::Status,
                    state: 'failed',
                    compactResult: ['reason' => 'entitlement_revoked'],
                    safeError: 'entitlement_revoked',
                );
                $revocationFinished = $this->runs->finishRun($context, $runId, $lease, 'rejected');
                if (! $revocationFinished) {
                    $leaseLost = true;
                    throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_lost_on_revocation');
                }

                return $this->runs->find($context, $runId) ?? $run;
            }

            $turnSeq = $this->resolveExplicitTurnSeq($context, $run);

            $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);

            $priorSteps = $this->runs->listSteps($context, $runId);
            $inputTokens = 0;
            $outputTokens = 0;
            $verifiedUsageSeen = false;
            foreach ($priorSteps as $step) {
                if ($step->inputTokens !== null || $step->outputTokens !== null) {
                    $inputTokens += (int) ($step->inputTokens ?? 0);
                    $outputTokens += (int) ($step->outputTokens ?? 0);
                    $verifiedUsageSeen = true;
                }
            }
            foreach ($priorSteps as $step) {
                if ($verifiedUsageSeen && ! $profile->exceedsUsageBudget($inputTokens, $outputTokens)
                    && $step->operation === OfficeOperation::Commit && in_array($step->state, ['waiting', 'dispatched'], true)) {
                    $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);
                    $this->commits->resumeStep($context, $runId, $step->stepId);
                }
            }

            $messages = is_array($run->input['messages'] ?? null) ? $run->input['messages'] : [];
            $tools = is_array($run->input['tools'] ?? null) ? $run->input['tools'] : [];

            $turnIdentity = new TurnAttemptIdentity(
                tenantId: $context->tenantId,
                runId: $run->runId,
                sourceEventId: $run->sourceEventId,
                turnSeq: $turnSeq,
            );
            $port = ($this->portFactory)($context, $turnIdentity);

            $assistantText = '';
            $budgetExceeded = $verifiedUsageSeen && $profile->exceedsUsageBudget($inputTokens, $outputTokens);
            $finished = false;
            $executionFailed = $budgetExceeded;

            if (! $budgetExceeded) {
                $cancelled = function () use ($context, $runId, $lease, &$leaseDeadlineEpoch): bool {
                    $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);

                    return false;
                };
                foreach ($port->stream($messages, $tools, $profile, $cancelled) as $event) {
                    $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);
                    $type = $event['type'] ?? null;

                    if ($type === 'textDelta' && is_string($event['text'] ?? null)) {
                        $assistantText .= $event['text'];

                        continue;
                    }

                    if ($type === 'usage') {
                        $actionKey = $event['actionKey'] ?? null;
                        if ($actionKey !== null && $this->runs->findStepByActionKey($context, $runId, $actionKey) !== null) {
                            continue;
                        }
                        $in = (int) ($event['inputTokens'] ?? 0);
                        $out = (int) ($event['outputTokens'] ?? 0);
                        $inputTokens += $in;
                        $outputTokens += $out;
                        $verifiedUsageSeen = true;
                        $this->runs->recordStep(
                            context: $context,
                            runId: $runId,
                            operation: OfficeOperation::Status,
                            state: 'finished',
                            executorActionKey: $actionKey,
                            inputTokens: $in,
                            outputTokens: $out,
                        );

                        if ($profile->exceedsUsageBudget($inputTokens, $outputTokens)) {
                            $budgetExceeded = true;
                            $executionFailed = true;
                            break;
                        }

                        continue;
                    }

                    if ($type === 'toolInputComplete' || $type === 'tool_call') {

                        if (! $verifiedUsageSeen || $budgetExceeded || $profile->exceedsUsageBudget($inputTokens, $outputTokens)) {
                            $executionFailed = true;
                            break;
                        }

                        $toolFailed = $this->dispatchToolEvent($context, $runId, $lease, $event);
                        if ($toolFailed) {
                            $executionFailed = true;
                        }

                        continue;
                    }

                    if ($type === 'error') {
                        $errorCode = $event['code'] ?? null;
                        if ($errorCode === ErrorCode::TemporarilyUnavailable) {

                            throw OfficeException::temporarilyUnavailable('vaulter_ai.llm_temporarily_unavailable');
                        }
                        $executionFailed = true;
                        break;
                    }

                    if ($type === 'finish') {
                        $finished = true;
                        break;
                    }
                }
            }

            if ($assistantText !== '') {
                $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);
                $this->runs->recordStep(
                    context: $context,
                    runId: $runId,
                    operation: OfficeOperation::Status,
                    state: $executionFailed ? 'failed' : 'finished',
                    compactResult: [
                        'assistant_text' => $assistantText,
                        'input_tokens' => $inputTokens,
                        'output_tokens' => $outputTokens,
                    ],
                );
            }

            $steps = $this->runs->listSteps($context, $runId);
            $nextState = $this->stateReducer->reduce(
                $steps,
                executionFailed: $executionFailed || ! $finished,
            );

            $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);

            $persisted = $this->runs->finishRun($context, $runId, $lease, $nextState);
            if (! $persisted) {
                $leaseLost = true;
                throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_lost_on_finish');
            }

            if (in_array($nextState, ['completed', 'rejected', 'cancelled'], true)) {
                $this->revokeRunDelegation($context, $runId, 'run_terminal_'.$nextState);
            }

            return $this->runs->find($context, $runId) ?? $run;
        } catch (Throwable $failure) {
            if (! $leaseLost) {
                $this->runs->releaseLease($context, $runId, $lease, 'reconcile');
            }

            throw $failure;
        }
    }

    public static function isRevokedEntitlement(HostProfile $profile): bool
    {
        return $profile->commands === []
            && $profile->maxTokens === 0
            && $profile->maxCostMicros === 0;
    }

    private function resolveExplicitTurnSeq(AiCallContext $context, OfficeRun $run): int
    {
        return $this->turnAttempts->allocatedSeq($context->tenantId, $run->runId, $run->sourceEventId);
    }

    private function ensureLeaseAlive(AiCallContext $context, string $runId, string $leaseToken, int $leaseDeadlineEpoch): int
    {
        $now = $this->nowEpoch();
        if ($now < $leaseDeadlineEpoch - $this->leaseSafetyMarginSeconds) {
            return $leaseDeadlineEpoch;
        }

        if ($this->leaseRenewer !== null && $now < $leaseDeadlineEpoch) {
            if ($this->leaseRenewer->renew($context, $runId, $leaseToken, $this->leaseSeconds)) {
                return $now + $this->leaseSeconds;
            }
            throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_expired');
        }

        if ($now >= $leaseDeadlineEpoch) {
            throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_expired');
        }

        return $leaseDeadlineEpoch;
    }

    private function nowEpoch(): int
    {
        return $this->nowEpochProvider !== null ? ($this->nowEpochProvider)() : time();
    }

    private function revokeRunDelegation(AiCallContext $context, string $runId, string $reason): void
    {
        $schoolId = is_string($context->attributes['school_id'] ?? null) && $context->attributes['school_id'] !== ''
            ? $context->attributes['school_id']
            : $context->tenantId;
        $this->delegationRevoker->revokeForRun($context->tenantId, $runId, $schoolId, $reason);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return bool true если вызов инструмента завершился ошибкой
     */
    private function dispatchToolEvent(AiCallContext $context, string $runId, string $lease, array $event): bool
    {
        $toolName = is_string($event['tool'] ?? null) ? $event['tool'] : '';
        $operation = OfficeOperation::fromToolName($toolName);
        if ($operation === null) {
            return true;
        }

        $rawInput = $event['input'] ?? '{}';
        if (is_string($rawInput)) {
            $decoded = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
            $inputArr = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawInput)) {
            $inputArr = $rawInput;
        } else {
            $inputArr = [];
        }

        $actionKey = is_string($event['providerToolCallId'] ?? null) ? $event['providerToolCallId'] : null;

        if ($operation === OfficeOperation::Commit) {
            $outcome = $this->commits->executeOrResume(
                context: $context,
                runId: $runId,
                resourceId: (string) ($inputArr['resource_id'] ?? ''),
                proposalId: (string) ($inputArr['proposal_id'] ?? ''),
                digest: (string) ($inputArr['digest'] ?? ''),
                preferredCommandId: is_string($inputArr['command_id'] ?? null) ? $inputArr['command_id'] : null,
                executorActionKey: $actionKey,
            );

            return ! $outcome['response']->ok;
        }

        // Keep each local Office mutation and its replay receipt in the same Files transaction.
        $database = app(OfficeDatabase::class);

        return $database->transaction(function () use ($database, $context, $runId, $lease, $operation, $inputArr, $actionKey) {
            $nowDb = $database->query('ai_runs')->getConnection()->selectOne('SELECT clock_timestamp() AS ts')->ts;
            $locked = $database->query('ai_runs')->where([
                'run_id' => $runId, 'tenant_id' => $context->tenantId, 'project_scope' => $context->projectScope,
                'effective_subject' => $context->effectiveSubject, 'lease_token' => $lease, 'state' => 'running',
            ])->where('lease_until', '>', $nowDb)->lockForUpdate()->first(['run_id']);
            if ($locked === null) {
                throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_expired');
            }
            if ($actionKey !== null && ($recorded = $this->runs->findStepByActionKey($context, $runId, $actionKey)) !== null) {
                return $recorded->state === 'failed';
            }
            $inputObj = json_decode(json_encode($inputArr, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $response = $this->office->handle($context, new OfficeRequest(
                version: 1,
                operation: $operation,
                input: $inputObj,
            ));

            $stepState = $response->ok
                ? ($operation === OfficeOperation::Verify ? 'verified' : 'finished')
                : 'failed';
            $this->runs->recordStep(
                context: $context,
                runId: $runId,
                operation: $operation,
                state: $stepState,
                resourceId: is_string($inputArr['resource_id'] ?? null) ? $inputArr['resource_id'] : null,
                proposalId: is_string($inputArr['proposal_id'] ?? null) ? $inputArr['proposal_id'] : null,
                executorActionKey: $actionKey,
                compactResult: $response->toArray(),
                safeError: $response->errorCode?->value,
            );

            return ! $response->ok;
        }, $context->tenantId, attempts: 1);
    }
}

final readonly class DatabaseRunLeaseRenewer implements RunLeaseRenewer
{
    public function __construct(private OfficeDatabase $database) {}

    public function renew(AiCallContext $context, string $runId, string $leaseToken, int $leaseSeconds): bool
    {
        return $this->database->transaction(fn () => $this->database->connection()->update(<<<'SQL'
            UPDATE files.v_ai_runs
            SET lease_until = clock_timestamp() + make_interval(secs => ?), updated_at = clock_timestamp()
            WHERE run_id = ? AND tenant_id = ? AND project_scope = ? AND effective_subject = ?
              AND lease_token = ? AND state = 'running' AND lease_until > clock_timestamp()
            SQL, [$leaseSeconds, $runId, $context->tenantId, $context->projectScope, $context->effectiveSubject, $leaseToken]) === 1,
            $context->tenantId);
    }
}

<?php

declare(strict_types=1);

namespace Platform\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Platform\Application\Lifecycle\PolicyDestructiveIntents;

/** Machine custody protocol only. Neither grants nor returned records authorize deletion or completion. */
final readonly class PolicyIntentHandlers
{
    public function __construct(private TenantContext $tenant, private PolicyDestructiveIntents $intents, private IdempotencyRegistry $registry) {}

    public function authorize(OperationRequest $request): string
    {
        $scope = $request->scope;
        $grants = config('platform.wire.policy_intent_machine_grants', []);
        $callerGrants = is_array($grants) ? ($grants[$request->caller->service] ?? null) : null;
        $allowed = is_array($callerGrants) ? ($callerGrants[$request->operation->id] ?? null) : null;
        if ($request->actorCredential !== null || $scope['type'] !== 'school' || $scope['owner'] !== 'platform'
            || ! is_string($scope['id']) || ! Str::isUuid($scope['id']) || strtolower($scope['id']) !== $scope['id']
            || $scope['purpose'] !== substr($request->operation->id, strlen('platform.'))
            || ! is_array($allowed) || ! is_array($allowed[$scope['id']] ?? null)
            || ! in_array($request->payload['policy_key'], $allowed[$scope['id']], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return 'service:'.$request->caller->service;
    }

    public function prepareAcquire(OperationRequest $request, string $hash, string $binding): void
    {
        // Do not create custody when this transport id already belongs to a different command.
        $stored = $this->registry->find($request->caller->service, $request->operationId);
        if ($stored !== null) {
            $matches = $request->fingerprint?->matchesStored($stored->inputHash) ?? hash_equals($stored->inputHash, $hash);
            if (! $matches || $stored->authorizationBinding !== $binding) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }
        }
        try {
            $this->tenant->runFor(new TenantKey('school', $request->scope['id']), fn () => $this->intents->acquireForCaller(
                $request->caller->service, $request->operationId, $request->payload['policy_key'], $request->payload['batch_hash'],
            ));
        } catch (InvalidArgumentException) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }
    }

    public function acquire(OperationRequest $request): HandlerResult
    {
        return $this->readRecord($request, $request->operationId);
    }

    public function read(OperationRequest $request): HandlerResult
    {
        $this->authorize($request);

        return $this->readRecord($request, $request->payload['intent_operation_id']);
    }

    private function readRecord(OperationRequest $request, string $operationId): HandlerResult
    {
        try {
            $record = $this->tenant->runFor(new TenantKey('school', $request->scope['id']), fn () => $this->intents->readForCaller(
                $request->caller->service, $operationId, $request->payload['policy_key'], $request->payload['batch_hash'],
            ));
        } catch (InvalidArgumentException) {
            throw new WireException(ErrorCode::NotFound);
        }

        return new HandlerResult(['result' => [
            'intent_operation_id' => $record['operation_id'], 'school_id' => $record['school_id'],
            'caller_service' => $record['caller_service'], 'policy_key' => $record['policy_key'],
            'batch_hash' => $record['batch_hash'], 'retention_days' => $record['retention_days'],
            'status' => $record['status'], 'completion_receipt_hash' => $record['completion_receipt_hash'],
        ]]);
    }
}

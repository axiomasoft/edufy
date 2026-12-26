<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Application\Workspace\StudentWorkspaceOperations;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class HttpActorPrincipal implements ActorPrincipal
{
    public function __construct(private ?WireClient $client) {}

    public function accountIdForRun(?string $credential, ?string $schoolId, string $runId, string $operation): string
    {
        if (! $credential || ! Str::isUuid($schoolId) || ! Str::isUuid($runId)
            || ! in_array($operation, ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide', 'ai.runs.events.read'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($this->client === null || DB::transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $result = $this->client->call('identity.principals.validate_run_delegation', [
            'audience' => 'ai', 'school_id' => $schoolId, 'run_id' => $runId, 'operation' => $operation,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate_run_delegation'],
            actorCredential: $credential));
        if (! $result->ok() || $result->pending()) {
            throw new WireException($result->error ?? ErrorCode::Unavailable);
        }
        $facts = $result->data['result'] ?? [];
        if (($facts['credential_type'] ?? null) !== 'async_run_delegation' || ($facts['school_id'] ?? null) !== $schoolId
            || ($facts['run_id'] ?? null) !== $runId || ($facts['operation'] ?? null) !== $operation
            || ! Str::isUuid($facts['account_id'] ?? null)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $facts['account_id'];
    }

    public function accountId(?string $credential, ?string $schoolId, string $operation): string
    {
        if ($credential === null || $credential === '') {
            throw new WireException(ErrorCode::Unauthenticated);
        }
        $workspace = in_array($operation, array_map(
            static fn (string $path): string => 'ai.'.str_replace(['-', '/'], ['_', '.'], $path),
            array_keys(StudentWorkspaceOperations::OPERATIONS),
        ), true);
        if ($schoolId === null || ! Str::isUuid($schoolId)
            || (! $workspace && ! in_array($operation, ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide'], true))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($this->client === null) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $result = $this->client->call('identity.principals.validate', $workspace ? ['audience' => 'ai'] : ['audience' => 'ai', 'school_id' => $schoolId, 'operation' => $operation], new CallContext(
            CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $credential,
        ));
        if (! $result->ok() || $result->pending()) {
            throw new WireException(in_array($result->error, [ErrorCode::Forbidden, ErrorCode::Unauthenticated], true)
                ? ErrorCode::Forbidden : ErrorCode::Unavailable);
        }
        $account = $result->data['result']['account_id'] ?? null;
        if (! is_string($account) || ! Str::isUuid($account)) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $facts = $result->data['result'];
        // Workspace operations require an unscoped session. Run delegations never authorize them.
        if ($workspace) {
            if (array_intersect(['credential_type', 'school_id', 'operation'], array_keys($facts)) !== []) {
                throw new WireException(ErrorCode::Forbidden);
            }

            return $account;
        }
        // The owner authenticates the type from storage, never from token shape or a
        // failed contextual lookup. Legacy actors still pass every AI authorization check.
        $authenticated = match ($facts['credential_type'] ?? null) {
            'legacy_session' => ! array_key_exists('school_id', $facts) && ! array_key_exists('operation', $facts),
            'delegated_ai' => ($facts['school_id'] ?? null) === $schoolId && ($facts['operation'] ?? null) === $operation,
            default => false,
        };
        if (! $authenticated) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $account;
    }
}

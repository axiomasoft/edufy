<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Wire\Client\CallContext as WireCallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Files\Application\Ports\Identity\RunDelegationPort;
use SensitiveParameter;
use Throwable;
use Vaulter\Ai\Core\Exceptions\OfficeException;

interface RunDelegationRevoker
{
    public function revokeForRun(string $tenantId, string $runId, string $schoolId, string $reason): void;
}

interface ActorCredentialProvider
{
    public function forRun(
        string $tenantId,
        string $runId,
        string $schoolId,
        string $actorId,
        string $audience,
        string $operation,
    ): string;
}

final readonly class FilesRunDelegationCredentialProvider implements ActorCredentialProvider, RunDelegationPort, RunDelegationRevoker
{
    public const int MAX_TTL_SECONDS = 900;

    public const array DEFAULT_PERMISSIONS = ['app.vaulter.ai.use'];

    public const array DEFAULT_OPERATIONS = [
        'ai.runs.request',
        'ai.runs.read',
        'ai.runs.events.read',
    ];

    public function __construct(
        private RunDelegationStore $store,
        private WireClient $identityWireClient,
        private ?Closure $nowProvider = null,
    ) {}

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $operations
     */
    public function delegateAsyncRun(
        string $schoolId,
        string $runId,
        #[SensitiveParameter] string $liveSchoolSourceCredential,
        int $ttlSeconds,
        array $permissions,
        array $operations,
    ): WireResult {
        $opId = WireCallContext::uuid();

        return $this->identityWireClient->call(
            operationId: 'identity.principals.delegate_async_run',
            payload: [
                'audience' => EdufyControLlmPort::AI_AUDIENCE,
                'school_id' => $schoolId,
                'run_id' => $runId,
                'permissions' => array_values($permissions),
                'operations' => array_values($operations),
                'ttl_seconds' => $ttlSeconds,
            ],
            context: new WireCallContext(
                operationId: $opId,
                correlationId: $opId,
                scope: [
                    'type' => 'school',
                    'owner' => 'identity',
                    'id' => $schoolId,
                    'purpose' => 'principals.delegate_async_run',
                ],
                actorCredential: $liveSchoolSourceCredential,
                reason: 'vaulter_ai_office_run_dispatch',
            ),
        );
    }

    public function revokeDelegation(
        string $schoolId,
        string $delegationId,
        string $runId,
        string $reason,
    ): WireResult {
        $opId = WireCallContext::uuid();

        return $this->identityWireClient->call(
            operationId: 'identity.principals.revoke_delegation',
            payload: [
                'delegation_id' => $delegationId,
                'run_id' => $runId,
                'reason' => $reason,
            ],
            context: new WireCallContext(
                operationId: $opId,
                correlationId: $opId,
                scope: [
                    'type' => 'school',
                    'owner' => 'identity',
                    'id' => $schoolId,
                    'purpose' => 'principals.revoke_delegation',
                ],
                reason: $reason,
            ),
        );
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $operations
     */
    public function mintForHttpDispatch(
        string $tenantId,
        string $runId,
        string $schoolId,
        string $actorId,
        #[SensitiveParameter] string $liveSchoolSourceCredential,
        int $ttlSeconds = self::MAX_TTL_SECONDS,
        array $permissions = self::DEFAULT_PERMISSIONS,
        array $operations = self::DEFAULT_OPERATIONS,
    ): RunDelegationRecord {
        if ($operations !== self::DEFAULT_OPERATIONS || $permissions !== self::DEFAULT_PERMISSIONS
            || $schoolId !== $tenantId || $liveSchoolSourceCredential === '' || $ttlSeconds < 30 || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_invalid');
        }

        $mintedAt = $this->nowUtc();
        $current = $this->store->find($tenantId, $runId);
        if ($current !== null && $current->expiresAt > $mintedAt && $current->actorId === $actorId && $current->schoolId === $schoolId) {
            return $current;
        }
        $result = $this->delegateAsyncRun(
            schoolId: $schoolId,
            runId: $runId,
            liveSchoolSourceCredential: $liveSchoolSourceCredential,
            ttlSeconds: $ttlSeconds,
            permissions: $permissions,
            operations: $operations,
        );

        if (! $result->ok() || $result->pending() || ! is_array($result->data)) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_failed');
        }

        $body = $result->data['result'] ?? null;
        if (
            ! is_array($body)
            || ! is_string($body['delegation_id'] ?? null)
            || ! is_string($body['actor_credential'] ?? null)
            || ! is_string($body['expires_at'] ?? null)
            || ($body['credential_type'] ?? null) !== 'async_run_delegation'
            || ($body['audience'] ?? null) !== EdufyControLlmPort::AI_AUDIENCE
            || ($body['school_id'] ?? null) !== $schoolId
            || ($body['run_id'] ?? null) !== $runId
            || ($body['account_id'] ?? null) !== $actorId
            || ! is_array($body['operations'] ?? null)
        ) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_malformed');
        }

        $grantedOperations = [];
        foreach ($body['operations'] as $op) {
            if (is_string($op) && $op !== '') {
                $grantedOperations[] = $op;
            }
        }
        if (array_diff(self::DEFAULT_OPERATIONS, $grantedOperations) !== []
            || array_diff($grantedOperations, self::DEFAULT_OPERATIONS) !== []) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_malformed');
        }

        try {
            $returnedExpiresAt = (new DateTimeImmutable($body['expires_at']))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_malformed');
        }

        if ($returnedExpiresAt <= $mintedAt) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_expired');
        }

        $boundedSeconds = min($ttlSeconds, self::MAX_TTL_SECONDS);
        $maxAllowedExpiresAt = $mintedAt->modify('+'.$boundedSeconds.' seconds');
        $effectiveExpiresAt = $returnedExpiresAt < $maxAllowedExpiresAt
            ? $returnedExpiresAt
            : $maxAllowedExpiresAt;

        $record = new RunDelegationRecord(
            delegationId: $body['delegation_id'],
            tenantId: $tenantId,
            runId: $runId,
            schoolId: $schoolId,
            actorId: $actorId,
            audience: EdufyControLlmPort::AI_AUDIENCE,
            operations: $grantedOperations,
            actorCredential: $body['actor_credential'],
            expiresAt: $effectiveExpiresAt,
            mintedAt: $mintedAt,
        );

        try {
            $winner = $this->store->put($record);
        } finally {
            if (($winner->delegationId ?? null) !== $record->delegationId) {
                try {
                    $this->revokeDelegation($schoolId, $record->delegationId, $runId, 'unused_dispatch_grant');
                } catch (Throwable) {
                    // Identity also enforces the grant's bounded lifetime.
                }
            }
        }

        return $winner;
    }

    public function forRun(
        string $tenantId,
        string $runId,
        string $schoolId,
        string $actorId,
        string $audience,
        string $operation,
    ): string {
        $record = $this->store->find($tenantId, $runId);
        if ($record === null) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
        }

        $now = $this->nowUtc();
        $hardDeadline = $record->mintedAt->setTimezone(new DateTimeZone('UTC'))
            ->modify('+'.self::MAX_TTL_SECONDS.' seconds');
        $recordExpiresAt = $record->expiresAt->setTimezone(new DateTimeZone('UTC'));

        if (
            $record->tenantId !== $tenantId
            || $record->runId !== $runId
            || $record->schoolId !== $schoolId
            || $record->actorId !== $actorId
            || $record->audience !== $audience
            || ! in_array($operation, $record->operations, true)
            || $record->actorCredential === ''
            || $now >= $recordExpiresAt
            || $now >= $hardDeadline
        ) {
            throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
        }

        return $record->actorCredential;
    }

    public function revokeForRun(string $tenantId, string $runId, string $schoolId, string $reason): void
    {
        $deleted = $this->store->delete($tenantId, $runId);
        if ($deleted === null) {
            return;
        }

        try {
            $this->revokeDelegation(
                schoolId: $schoolId,
                delegationId: $deleted->delegationId,
                runId: $runId,
                reason: $reason,
            );
        } catch (Throwable) {

        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        return $this->nowProvider !== null
            ? ($this->nowProvider)()->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}

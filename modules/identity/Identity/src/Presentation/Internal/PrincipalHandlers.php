<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Principals\ResolvePrincipals;
use Identity\Application\Principals\ValidateActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\LoginSession;
use Illuminate\Support\Str;

/** Owner handlers for identity.principals.exchange, identity.principals.validate and identity.principal.resolve. */
final readonly class PrincipalHandlers
{
    public function __construct(
        private IdentitySessionGate $sessions,
        private ExchangeActorCredential $exchange,
        private ValidateActorCredential $validate,
        private ResolvePrincipals $resolve,
    ) {}

    public function exchange(OperationRequest $request, ?string $sessionId, ?string $accountId): HandlerResult
    {
        // This operation authenticates the login session, never a forwarded credential.
        // Existing credentials have no tenant/permission provenance from which to
        // derive a constrained delegation. Do not silently substitute a cookie actor.
        if ($request->actorCredential !== null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $audience = $request->payload['audience'] ?? null;
        if (! is_string($audience) || ! is_string($sessionId) || ! is_string($accountId)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $session = $this->sessions->current($sessionId, $accountId);
        if (! $session instanceof LoginSession) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $schoolId = $request->payload['school_id'] ?? null;
        $permissions = $request->payload['permissions'] ?? null;
        if ($schoolId !== null && (($request->scope['type'] ?? null) !== 'school'
            || ($request->scope['owner'] ?? null) !== 'identity' || ($request->scope['id'] ?? null) !== $schoolId)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        try {
            $issued = $this->exchange->execute($session, $audience, $schoolId, $permissions);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        }
        if ($issued === null) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new HandlerResult(['result' => $issued]);
    }

    public function validate(OperationRequest $request): HandlerResult
    {
        $secret = $request->actorCredential;
        $audience = $request->payload['audience'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($audience)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        try {
            $result = $this->validate->execute($secret, $audience, $request->payload['school_id'] ?? null, $request->payload['operation'] ?? null);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable);
        }
        if ($result === null) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new HandlerResult(['result' => $result]);
    }

    public function bindRunDelegations(HandlerRegistry $handlers): void
    {
        $handlers->bind('identity.principals.validate_run_delegation', $this->validateRunDelegation(...));
        $handlers->bind('identity.principals.delegate_async_run', $this->delegateAsyncRun(...));
        $handlers->bind('identity.principals.revoke_delegation', $this->revokeDelegation(...), $this->delegationBinding(...));
    }

    public function validateRunDelegation(OperationRequest $request): HandlerResult
    {
        $p = $request->payload;
        if ($request->caller->service !== 'ai' || $request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $facts = $this->validate->validateRunDelegation($request->actorCredential ?? '', $p['audience'], $p['school_id'], $p['run_id'], $p['operation']);

        return new HandlerResult(['result' => $facts ?? throw new WireException(ErrorCode::Forbidden)]);
    }

    public function delegateAsyncRun(OperationRequest $request): HandlerResult
    {
        if ($request->scope['type'] !== 'school' || $request->scope['id'] !== $request->payload['school_id']) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $grant = $this->validate->delegateAsyncRun($request->actorCredential ?? '', $request->caller->service, $request->payload);

        return new HandlerResult(['result' => $grant ?? throw new WireException(ErrorCode::Forbidden)]);
    }

    public function delegationBinding(OperationRequest $request): string
    {
        if ($request->caller->service !== 'files' || $request->scope['type'] !== 'school' || ! is_string($request->scope['id'])) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return 'files:'.$request->scope['id'].':'.$request->payload['run_id'];
    }

    public function revokeDelegation(OperationRequest $request): HandlerResult
    {
        $this->delegationBinding($request);
        $result = $this->validate->revokeDelegation($request->payload['delegation_id'], $request->scope['id'],
            $request->payload['run_id'], $request->caller->service);

        return new HandlerResult(['result' => $result ?? throw new WireException(ErrorCode::NotFound)]);
    }

    public function resolve(OperationRequest $request): HandlerResult
    {
        // Platform facts only: a foreign or school envelope is refused before any read.
        if (($request->scope['owner'] ?? null) !== 'identity' || ($request->scope['type'] ?? null) !== 'platform' || ($request->scope['id'] ?? null) !== null) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'identity.platform_scope_required']]);
        }
        $ids = $request->payload['account_ids'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > ResolvePrincipals::MAX_IDS) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/account_ids', 'reason' => 'identity.account_ids_1_200']]);
        }
        foreach ($ids as $i => $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/account_ids/'.$i, 'reason' => 'identity.uuid_required']]);
            }
        }

        return new HandlerResult(['result' => ['accounts' => $this->resolve->execute(array_values(array_unique($ids)))]]);
    }
}

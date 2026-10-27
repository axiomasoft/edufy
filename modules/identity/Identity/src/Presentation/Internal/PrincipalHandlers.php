<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\ErrorCode;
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
        $issued = $this->exchange->execute($session, $audience);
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
        $result = $this->validate->execute($secret, $audience);
        if ($result === null) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new HandlerResult(['result' => $result]);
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

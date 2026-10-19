<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Principals\ValidateActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\LoginSession;

/** Owner handlers for identity.principals.exchange and identity.principals.validate. */
final readonly class PrincipalHandlers
{
    public function __construct(
        private IdentitySessionGate $sessions,
        private ExchangeActorCredential $exchange,
        private ValidateActorCredential $validate,
    ) {}

    public function exchange(OperationRequest $request, ?string $sessionId, ?string $accountId): HandlerResult
    {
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
}

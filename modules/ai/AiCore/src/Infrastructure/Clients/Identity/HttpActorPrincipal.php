<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ActorPrincipal;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

final readonly class HttpActorPrincipal implements ActorPrincipal
{
    public function __construct(private ?WireClient $client) {}

    public function accountId(?string $credential): string
    {
        if ($credential === null || $credential === '') {
            throw new WireException(ErrorCode::Unauthenticated);
        }
        if ($this->client === null) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $result = $this->client->call('identity.principals.validate', ['audience' => 'ai'], new CallContext(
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

        return $account;
    }
}

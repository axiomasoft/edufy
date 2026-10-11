<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Moderation\Application\Ports\Identity\ActorPrincipals;
use Throwable;

/** C5.1: resolves an actor credential through identity.principals.validate; outage fails closed as unavailable. */
final readonly class HttpActorPrincipals implements ActorPrincipals
{
    public const OPERATION = 'identity.principals.validate';

    public function __construct(private WireClient $client) {}

    public function accountId(string $credential): ?string
    {
        try {
            $result = $this->client->call(self::OPERATION, ['audience' => 'moderation'], new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential,
            ));
        } catch (Throwable $e) {
            throw new CapabilityUnavailable('moderation.identity.principals.validate', 'identity', 'wire:'.$e::class);
        }
        if (! $result->ok()) {
            if (in_array($result->error, [ErrorCode::Unauthenticated, ErrorCode::Forbidden, ErrorCode::NotFound, ErrorCode::Invalid], true)) {
                return null;
            }
            throw new CapabilityUnavailable('moderation.identity.principals.validate', 'identity', 'wire:'.($result->error->value ?? 'unknown'));
        }
        $account = is_array($result->data) ? ($result->data['result']['account_id'] ?? null) : null;

        return is_string($account) && $account !== '' ? $account : null;
    }
}

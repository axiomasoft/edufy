<?php

declare(strict_types=1);

namespace Files\Infrastructure\Clients;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\ErrorCode;
use Files\Application\Permissions\CanonicalActor;
use Throwable;

/** Resolves an opaque actor credential through identity.principals.validate. Outage is not an account id. */
final readonly class HttpCanonicalActor implements CanonicalActor
{
    public function __construct(private WireCaller $wire) {}

    public function accountId(?string $credential): ?string
    {
        if ($credential === null || $credential === '') {
            return null;
        }
        $client = $this->wire->client('identity');
        if ($client === null) {
            return null;
        }
        try {
            $result = $client->call('identity.principals.validate', ['audience' => 'files'], new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential,
            ));
        } catch (Throwable) {
            return null;
        }
        if (! $result->ok() || ! is_array($result->data)) {
            if ($result->error === ErrorCode::Unavailable || $result->error === ErrorCode::Timeout) {
                return null;
            }

            return null;
        }
        $account = $result->data['result']['account_id'] ?? null;

        return is_string($account) && $account !== '' ? $account : null;
    }
}

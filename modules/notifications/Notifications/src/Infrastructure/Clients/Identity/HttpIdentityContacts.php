<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Identity;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\Identity\ContactDirectory;

final readonly class HttpIdentityContacts implements ContactDirectory
{
    public const OPERATION = 'identity.contacts.resolve';

    /** @param Closure(): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function resolve(array $accountIds, string $purpose): array
    {
        $result = $this->client->call(self::OPERATION, [
            'account_ids' => array_values($accountIds),
            'purpose' => $purpose,
        ], ($this->context)());
        if (! $result->ok()) {
            throw new CapabilityUnavailable('notifications.identity.contacts.resolve', 'identity', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
        $body = $result->data['result'] ?? null;
        if (! is_array($body) || ! is_array($body['contacts'] ?? null) || ! is_array($body['refusals'] ?? null)) {
            throw new CapabilityUnavailable('notifications.identity.contacts.resolve', 'identity', 'wire:contract_violation:unknown');
        }

        return ['contacts' => array_values($body['contacts']), 'refusals' => array_values($body['refusals'])];
    }
}

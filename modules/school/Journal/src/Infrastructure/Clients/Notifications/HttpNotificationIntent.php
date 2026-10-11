<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Clients\Notifications;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Journal's own adapter for notifications.intents.submit. Recipient ids are already Journal's. */
final readonly class HttpNotificationIntent
{
    public const string OPERATION = 'notifications.intents.submit';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    /** @param list<string> $recipientIds */
    public function submit(
        string $category,
        string $authorizationRef,
        int $revision,
        string $purpose,
        int $purposeVersion,
        array $recipientIds,
        string $deliveryKey,
        bool $sensitive = false,
    ): string {
        $result = $this->client->call(self::OPERATION, [
            'category' => $category,
            'audience_ref' => $authorizationRef,
            'visibility_revision' => $revision,
            'purpose' => $purpose,
            'purpose_version' => $purposeVersion,
            'recipient_ids' => $recipientIds,
            'delivery_key' => $deliveryKey,
            'sensitive' => $sensitive,
        ], ($this->context)('intents.submit'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable('school.notifications.intents.submit', 'notifications', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
        $id = $result->data['result']['intent_id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new CapabilityUnavailable('school.notifications.intents.submit', 'notifications', 'wire:contract_violation:unknown');
        }

        return $id;
    }
}

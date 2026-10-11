<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Contracts\TransferNotifier;
use Contingent\Infrastructure\Clients\Notifications\HttpTransferNotifier;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * C1.1: the notifications owner at notifications.intents.submit, scripted under the real HttpTransferNotifier (so the
 * after-commit deferral, batching and delivery keys are the production ones). The wire adapter is covered against the
 * contract double in tests/Unit/Clients/Notifications.
 */
final class ScriptedTransferNotifications
{
    /** @var list<array{category: string, audience_ref: string, purpose: string, recipient_ids: list<string>, delivery_key: string}> */
    public array $intents = [];

    public bool $refuse = false;

    public static function bind(): self
    {
        $owner = new self;
        app()->instance(self::class, $owner);
        app()->instance(TransferNotifier::class, new HttpTransferNotifier(function (string $category, string $audienceRef, int $revision, string $purpose, int $purposeVersion, array $recipientIds, string $deliveryKey) use ($owner): string {
            if ($owner->refuse) {
                throw new CapabilityUnavailable('school.notifications.intents.submit', 'notifications', 'wire:rejected:rejected');
            }
            $owner->intents[] = ['category' => $category, 'audience_ref' => $audienceRef, 'purpose' => $purpose, 'recipient_ids' => $recipientIds, 'delivery_key' => $deliveryKey];

            return 'intent-'.count($owner->intents);
        }));

        return $owner;
    }

    public static function current(): self
    {
        return app(self::class);
    }

    /** Intents delivered to one recipient, optionally for one transfer edge (purpose contingent.<edge>). */
    public function to(string $recipientId, ?string $edge = null): int
    {
        return count(array_filter($this->intents, static fn (array $intent): bool => in_array($recipientId, $intent['recipient_ids'], true)
            && ($edge === null || $intent['purpose'] === 'contingent.'.$edge)));
    }
}

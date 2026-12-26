<?php

declare(strict_types=1);

namespace Notifications\Application\Routing;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

/** Audience ids come from the owner payload. This class does not read Journal, Clubs or School. */
final readonly class ResolveRecipients
{
    /**
     * @param  array{category: string, audience: string, entity_field?: string, visibility?: string}  $route
     * @return list<string>
     */
    public function resolve(EventEnvelopeData $event, array $route): array
    {
        RuntimeOwnerAdmission::requireFor('notifications.recipients.resolve', 'notifications');
        $given = $this->stringList($event->payload['recipient_ids'] ?? null);
        if ($given !== []) {
            return $given;
        }

        $recipientIds = match ($route['audience']) {
            'user' => [$this->requiredPayload($event, 'user_id')],
            'user_if_present' => $this->optionalUser($event),
            'billing' => $this->billingRecipientIds($event),
            'enrollment_decision' => $this->optionalUser($event),
            default => [],
        };

        return array_values(array_unique($recipientIds));
    }

    /**
     * @param  array{audience: string}  $route
     * @return list<string>
     */
    public function potentialParentIds(EventEnvelopeData $event, array $route): array
    {
        return [];
    }

    /** @return list<string> */
    private function optionalUser(EventEnvelopeData $event): array
    {
        $userId = $event->payload['user_id'] ?? null;

        return is_string($userId) && $userId !== '' ? [$userId] : [];
    }

    /** @return list<string> */
    private function billingRecipientIds(EventEnvelopeData $event): array
    {
        $initiatedBy = $event->payload['initiated_by'] ?? null;
        if (! is_string($initiatedBy) || $initiatedBy === '') {
            throw new \LogicException("Событие {$event->name} не содержит получателей billing-эскалации.");
        }

        return [$initiatedBy];
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }
        $ids = [];
        foreach ($value as $id) {
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function requiredPayload(EventEnvelopeData $event, string $key): string
    {
        $value = $event->payload[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Событие {$event->name} не содержит {$key}.");
        }

        return $value;
    }
}

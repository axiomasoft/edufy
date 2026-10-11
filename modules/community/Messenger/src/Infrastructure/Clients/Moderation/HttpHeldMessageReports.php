<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Messenger\Application\Ports\Moderation\HeldMessageReports;

/**
 * C5.1: opens the moderation report of a held message through the named, idempotent moderation command. The held
 * message key is derived by the caller from the channel and client message id, so a retried hold reuses one report.
 */
final readonly class HttpHeldMessageReports implements HeldMessageReports
{
    public const string OPERATION = 'moderation.held_message_reports.open';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function open(?string $schoolId, string $senderId, ?string $heldMessageKey = null): string
    {
        $context = ($this->context)('held_message_reports.open', $schoolId);
        $result = $this->client->call(self::OPERATION, [
            'school_id' => $schoolId,
            'sender_id' => $senderId,
            'held_message_key' => $heldMessageKey ?? $context->operationId,
        ], $context);
        $id = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_string($id) || $id === '') {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $id;
    }
}

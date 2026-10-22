<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Identity;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Application\Ports\Identity\AccountReader;

/**
 * Live recipients over identity.principal.resolve: keeps notifiable accounts and answers their canonical id
 * (same contract as the retired notification_recipient_ids). Batches of 200; doubt fails closed.
 */
final readonly class HttpAccountReader implements AccountReader
{
    private const int BATCH = 200;

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function notificationRecipientIds(array $userIds): array
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('identity.principal.resolve must not be called inside a DB transaction.');
        }
        $recipients = [];
        foreach (array_chunk(array_values(array_unique($userIds)), self::BATCH) as $batch) {
            $result = $this->client->call('identity.principal.resolve', ['account_ids' => $batch], ($this->context)('principal.resolve'));
            $accounts = $result->data['result']['accounts'] ?? null;
            if (! $result->ok() || $result->pending() || ! is_array($accounts) || count($accounts) !== count($batch)) {
                throw new CapabilityUnavailable('notifications.identity.principal.resolve', 'identity', 'wire:principal_unavailable');
            }
            foreach ($accounts as $i => $row) {
                if (! is_array($row) || ($row['account_id'] ?? null) !== $batch[$i] || ! is_bool($row['notifiable'] ?? null)) {
                    throw new CapabilityUnavailable('notifications.identity.principal.resolve', 'identity', 'wire:contract_violation');
                }
                if ($row['notifiable'] && is_string($row['canonical_id'] ?? null)) {
                    $recipients[$row['canonical_id']] = true;
                }
            }
        }

        return array_keys($recipients);
    }
}

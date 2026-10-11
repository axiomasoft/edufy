<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Notifications;

use Closure;
use Contingent\Contracts\TransferNotifier;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

/**
 * C1.1: transfer notifications are owner intents of the notifications service (notifications.intents.submit, B5.1).
 * The recipients are the school's own decision (local permission layer); the intent leaves only after the transfer
 * transaction commits, so a rolled-back transfer never notifies. Each intent is idempotent by its delivery key; an owner
 * refusal after commit does not undo the school fact and is reported (durable redelivery: wave-C proposal).
 */
final readonly class HttpTransferNotifier implements TransferNotifier
{
    public const string CATEGORY = 'enrollment';

    private const int BATCH = 100;

    /** @param Closure(string, string, int, string, int, list<string>, string): string $submit category, audience ref, visibility revision, purpose, purpose version, recipients, delivery key */
    public function __construct(private Closure $submit) {}

    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void
    {
        $recipients = array_values(array_unique(array_filter($userIds, static fn (mixed $id): bool => is_string($id) && $id !== '')));
        $transfer = $payload['transfer_id'] ?? '';
        $edge = $payload['edge'] ?? '';
        if ($recipients === [] || $transfer === '' || $edge === '') {
            return;
        }
        sort($recipients);
        DB::afterCommit(function () use ($recipients, $transfer, $edge, $schoolId): void {
            foreach (array_chunk($recipients, self::BATCH) as $batch) {
                $key = 'contingent.transfer:'.$transfer.':'.$edge.':'.$schoolId.':'.hash('sha256', implode(',', $batch));
                try {
                    ($this->submit)(self::CATEGORY, 'school:'.$schoolId.':transfer:'.$transfer, 1, 'contingent.'.$edge, 1, $batch, $key);
                } catch (CapabilityUnavailable $refused) {
                    report($refused);
                }
            }
        });
    }
}

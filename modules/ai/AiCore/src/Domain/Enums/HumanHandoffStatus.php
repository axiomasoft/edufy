<?php

declare(strict_types=1);

namespace AiCore\Domain\Enums;

/** Durable delivery state for a minimal educational human handoff. */
enum HumanHandoffStatus: string
{
    case Prepared = 'prepared';
    case PendingDispatch = 'pending_dispatch';
    case DeliveryUnknown = 'delivery_unknown';
    case ReceiverPersisted = 'receiver_persisted';
    case Claimed = 'claimed';
    case HumanAcknowledged = 'human_acknowledged';
    case ResponseSubmitted = 'response_submitted';
    case Cancelled = 'cancelled';
    case Withdrawn = 'withdrawn';
    case WithdrawnAfterDisclosure = 'withdrawn_after_disclosure';

    #[\NoDiscard]
    public function isTerminated(): bool
    {
        return match ($this) {
            self::Cancelled, self::Withdrawn, self::WithdrawnAfterDisclosure => true,
            default => false,
        };
    }

    #[\NoDiscard]
    public function isReconcilable(): bool
    {
        return match ($this) {
            self::PendingDispatch,
            self::DeliveryUnknown,
            self::ReceiverPersisted,
            self::Claimed,
            self::HumanAcknowledged,
            self::ResponseSubmitted => true,
            default => false,
        };
    }
}

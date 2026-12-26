<?php

declare(strict_types=1);

namespace Notifications\Domain\Enums;

/** Durable state machine for outbound external notification delivery intents. */
enum ExternalIntentState: string
{
    case Pending = 'pending';
    case Submitting = 'submitting';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case TimeoutBeforeAccept = 'timeout_before_accept';
    case Uncertain = 'uncertain';
}

<?php

declare(strict_types=1);

namespace Moderation\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** A human reviewer recorded a permanent held-review decision (allow, reject, or correction). */
final class ModerationHeldReviewDecided extends DomainEvent
{
    public static function name(): string
    {
        return 'moderation.held_review.decided';
    }
}

<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

/** Human held-review disposition action. */
enum HeldReviewDecisionKind: string
{
    case Allow = 'allow';
    case Reject = 'reject';
    case Revoke = 'revoke';

    #[\NoDiscard]
    public function toVerdict(): PrescreenVerdict
    {
        return $this === self::Allow ? PrescreenVerdict::Allowed : PrescreenVerdict::Rejected;
    }
}

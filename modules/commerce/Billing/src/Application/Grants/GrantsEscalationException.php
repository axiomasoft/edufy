<?php

declare(strict_types=1);

namespace Billing\Application\Grants;

use LogicException;

final class GrantsEscalationException extends LogicException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Grant job escalation: {$reason}");
    }
}

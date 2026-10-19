<?php

declare(strict_types=1);

namespace Messenger\Application\Gate;

use LogicException;
use Messenger\Contracts\GateDenyCode;

final class MessengerGateException extends LogicException
{
    public function __construct(public readonly GateDenyCode $denyCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $denyCode->value);
    }
}

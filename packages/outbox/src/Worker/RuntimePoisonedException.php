<?php

declare(strict_types=1);

namespace Edufy\Outbox\Worker;

use RuntimeException;

final class RuntimePoisonedException extends RuntimeException
{
    public const int EX_TEMPFAIL = 75;
}

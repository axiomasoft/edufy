<?php

declare(strict_types=1);

namespace Edufy\Sdk\ValueObjects;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class DateRangeValue
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {
        if ($to < $from) {
            throw new InvalidArgumentException('DateRangeValue end must not precede start.');
        }
    }

    public function contains(DateTimeImmutable $instant): bool
    {
        return $instant >= $this->from && $instant <= $this->to;
    }
}

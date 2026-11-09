<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\ValueObjects;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Local mutation prefix only: neither a historical completeness proof nor a principal grant. */
final readonly class JurisdictionAuthorityCut
{
    public function __construct(public string $epoch, public string $cursor)
    {
        if (! Str::isUuid($epoch) || $epoch !== strtolower($epoch)
            || preg_match('/^(0|[1-9][0-9]{0,19})$/D', $cursor) !== 1
            || (strlen($cursor) === 20 && strcmp($cursor, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('Invalid Government jurisdiction authority cut');
        }
    }

    public function equals(self $other): bool
    {
        return $this->epoch === $other->epoch && $this->cursor === $other->cursor;
    }
}

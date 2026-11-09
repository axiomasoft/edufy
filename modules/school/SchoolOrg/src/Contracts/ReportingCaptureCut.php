<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Institution-level mutation prefix, not a coverage or authorization witness. */
final readonly class ReportingCaptureCut
{
    public function __construct(public string $epoch, public string $cursor)
    {
        if (! Str::isUuid($epoch) || $epoch !== strtolower($epoch)
            || preg_match('/^(0|[1-9][0-9]{0,19})$/D', $cursor) !== 1
            || (strlen($cursor) === 20 && strcmp($cursor, '18446744073709551615') > 0)) {
            throw new InvalidArgumentException('Invalid School reporting capture cut');
        }
    }

    public function equals(self $other): bool
    {
        return $this->epoch === $other->epoch && $this->cursor === $other->cursor;
    }
}

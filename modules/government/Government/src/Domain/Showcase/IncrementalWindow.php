<?php

declare(strict_types=1);

namespace Government\Domain\Showcase;

use DateTimeImmutable;
use InvalidArgumentException;

/** A2.5: local copy of the stateless school Analytics value (D-1 / backfill date window); disposition local. */
final readonly class IncrementalWindow
{
    private function __construct(
        public DateTimeImmutable $targetDate,
        public bool $backfill,
        public ?DateTimeImmutable $rangeEnd = null,
    ) {}

    public static function nightly(DateTimeImmutable $runAt): self
    {
        $target = $runAt->modify('-1 day')->setTime(hour: 0, minute: 0, second: 0);
        $today = $runAt->setTime(hour: 0, minute: 0, second: 0);
        if ($target >= $today) {
            throw new InvalidArgumentException('Nightly analytics accepts only D-1.');
        }

        return new self(targetDate: $target, backfill: false);
    }

    public static function backfill(DateTimeImmutable $from, DateTimeImmutable $to): self
    {
        $start = $from->setTime(hour: 0, minute: 0, second: 0);
        $end = $to->setTime(hour: 0, minute: 0, second: 0);
        if ($start > $end) {
            throw new InvalidArgumentException('Backfill range is invalid.');
        }

        return new self(targetDate: $start, backfill: true, rangeEnd: $end);
    }

    /** @return list<DateTimeImmutable> */
    public function dates(DateTimeImmutable $runAt): array
    {
        if (! $this->backfill) {
            return [$this->targetDate];
        }

        $end = ($this->rangeEnd ?? $this->targetDate)->setTime(hour: 0, minute: 0, second: 0);
        $cursor = $this->targetDate;
        $dates = [];
        while ($cursor <= $end) {
            if ($cursor >= $runAt->setTime(hour: 0, minute: 0, second: 0)) {
                throw new InvalidArgumentException('Backfill cannot rewrite today or future dates.');
            }
            $dates[] = $cursor;
            $cursor = $cursor->modify('+1 day');
        }

        return $dates;
    }
}

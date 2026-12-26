<?php

declare(strict_types=1);

namespace Messenger\Domain\ValueObjects;

use InvalidArgumentException;

/** Half-open character/token offset range for projected voice transcripts. */
final readonly class WordTimingRange
{
    public function __construct(
        public int $start,
        public int $end,
    ) {
        if ($start < 0 || $end < $start) {
            throw new InvalidArgumentException("Invalid timing range [{$start}, {$end}].");
        }
    }

    /** @param array{start: int, end: int} $data */
    #[\NoDiscard]
    public static function fromArray(array $data): self
    {
        return new self($data['start'], $data['end']);
    }

    /** @return array{start: int, end: int} */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['start' => $this->start, 'end' => $this->end];
    }
}

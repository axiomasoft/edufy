<?php

declare(strict_types=1);

namespace Timetable\Contracts;

final readonly class SessionWriteResult
{
    public function __construct(
        public int $created = 0,
        public int $updated = 0,
        public int $cancelled = 0,
        public int $removed = 0,
        public int $skipped = 0,
    ) {}

    public function changed(): bool
    {
        return $this->created + $this->updated + $this->removed > 0;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return [
            'created' => $this->created,
            'updated' => $this->updated,
            'cancelled' => $this->cancelled,
            'removed' => $this->removed,
            'skipped' => $this->skipped,
        ];
    }
}

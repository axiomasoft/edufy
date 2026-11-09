<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

final class RetentionResult
{
    public int $candidates = 0;

    public int $purged = 0;

    /** @var array<string, int> */
    public array $skipped = [];

    public function skip(string $reason): void
    {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + 1;
    }

    /** @return array{candidates:int, purged:int, skipped:array<string,int>} */
    public function toArray(): array
    {
        return ['candidates' => $this->candidates, 'purged' => $this->purged, 'skipped' => $this->skipped];
    }
}

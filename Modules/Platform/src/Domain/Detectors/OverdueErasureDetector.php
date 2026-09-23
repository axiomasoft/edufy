<?php

declare(strict_types=1);

namespace Platform\Domain\Detectors;

use Carbon\CarbonImmutable;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\ModelSnapshot;

final readonly class OverdueErasureDetector
{
    /** @return list<string> */
    public function ids(CarbonImmutable $at): array
    {
        return ModelSnapshot::stringList(ErasureRequest::query()
            ->whereIn('status', ['received', 'in_progress'])
            ->where('sla_due_at', '<', $at)
            ->orderBy('sla_due_at')
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }
}

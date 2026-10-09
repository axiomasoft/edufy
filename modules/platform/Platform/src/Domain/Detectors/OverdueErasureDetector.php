<?php

declare(strict_types=1);

namespace Platform\Domain\Detectors;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Platform\Domain\Models\ErasureRequest;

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

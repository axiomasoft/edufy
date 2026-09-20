<?php

declare(strict_types=1);

namespace Files\Domain\Detectors;

use Carbon\CarbonImmutable;
use Files\Domain\Models\File;
use Platform\Domain\Models\ModelSnapshot;

final readonly class OrphanFilesDetector
{
    /** @return list<string> */
    public function idsOlderThan(CarbonImmutable $before): array
    {
        return ModelSnapshot::stringList(File::query()
            ->whereNull('attachable_type')
            ->whereNull('attachable_id')
            ->where('created_at', '<', $before)
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }
}

<?php

declare(strict_types=1);

namespace Files\Domain\Detectors;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Files\Domain\Models\File;

final readonly class HeldPurgeCandidatesDetector
{
    /** @return list<string> */
    public function ids(CarbonImmutable $olderThan, CarbonImmutable $at): array
    {
        $archive = File::query()
            ->where('created_at', '<', $olderThan)
            ->whereNull('bytes_purged_at')
            ->whereNotNull('retention_hold_reason')
            ->where('retention_hold_reason', '<>', 'investigation')
            ->pluck('id')
            ->all();
        $temporary = File::query()
            ->where('created_at', '<', $olderThan)
            ->whereNull('bytes_purged_at')
            ->where('retention_hold_until', '>', $at)
            ->pluck('id')
            ->all();
        $ids = array_values(array_unique([
            ...ModelSnapshot::stringList($archive),
            ...ModelSnapshot::stringList($temporary),
        ]));
        sort($ids);

        return $ids;
    }
}

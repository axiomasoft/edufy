<?php

declare(strict_types=1);

namespace Files\Domain\Detectors;

use Files\Domain\Models\File;

final readonly class MorphlessFkDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        $missingType = File::query()->whereNull('attachable_type')->whereNotNull('attachable_id')->pluck('id')->all();
        $missingId = File::query()->whereNotNull('attachable_type')->whereNull('attachable_id')->pluck('id')->all();
        $ids = array_values(array_unique([...$missingType, ...$missingId]));
        sort($ids);

        return $ids;
    }
}

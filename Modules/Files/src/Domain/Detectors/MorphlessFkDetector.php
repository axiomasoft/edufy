<?php

declare(strict_types=1);

namespace Files\Domain\Detectors;

use Files\Contracts\AttachableRegistry;
use Files\Domain\Models\File;

final readonly class MorphlessFkDetector
{
    public function __construct(private AttachableRegistry $registry) {}

    /** @return list<string> */
    public function ids(): array
    {
        $missingType = File::query()->whereNull('attachable_type')->whereNotNull('attachable_id')->pluck('id')->all();
        $missingId = File::query()->whereNotNull('attachable_type')->whereNull('attachable_id')->pluck('id')->all();
        $mismatchedNamedReferences = [];

        foreach ($this->registry->namedFileReferences() as $reference) {
            $file = File::query()->find($reference->fileId);

            if ($file === null || $file->getAttribute(key: 'attachable_type') !== $reference->attachableType || $file->getAttribute(key: 'attachable_id') !== $reference->attachableId) {
                $mismatchedNamedReferences[] = $reference->fileId;
            }
        }

        $ids = array_values(array_unique(array_filter(
            [...$missingType, ...$missingId, ...$mismatchedNamedReferences],
            is_string(...),
        )));
        sort($ids);

        return $ids;
    }
}

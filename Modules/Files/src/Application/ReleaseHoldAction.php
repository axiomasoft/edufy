<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\ReleaseHold;
use Files\Domain\Models\File;

final readonly class ReleaseHoldAction implements ReleaseHold
{
    public function release(string $fileId): File
    {
        $file = File::query()->findOrFail($fileId);
        $file->forceFill(['retention_hold_until' => null, 'retention_hold_reason' => null])->save();

        return $file;
    }
}

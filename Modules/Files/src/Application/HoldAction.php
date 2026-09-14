<?php

declare(strict_types=1);

namespace Files\Application;

use DateTimeInterface;
use Files\Contracts\Hold;
use Files\Domain\Models\File;
use InvalidArgumentException;

final readonly class HoldAction implements Hold
{
    private const array Reasons = ['investigation', 'academic_archive', 'legal_hold'];

    public function hold(string $fileId, DateTimeInterface $until, string $reason): File
    {
        if (! in_array($reason, self::Reasons, true) || $until <= now()) {
            throw new InvalidArgumentException('Причина или срок удержания файла некорректны.');
        }

        $file = File::query()->findOrFail($fileId);
        $file->forceFill(['retention_hold_until' => $until, 'retention_hold_reason' => $reason])->save();

        return $file;
    }
}

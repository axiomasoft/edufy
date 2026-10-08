<?php

declare(strict_types=1);

namespace Files\Application;

use DateTimeInterface;
use Files\Contracts\FileData;
use Files\Contracts\Hold as HoldContract;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final readonly class Hold implements HoldContract
{
    private const array Reasons = ['investigation', 'academic_archive', 'legal_hold'];

    public function __construct(private FileRetentionLock $lock) {}

    public function hold(string $fileId, DateTimeInterface $until, string $reason): FileData
    {
        if (! in_array($reason, self::Reasons, true) || $until <= now()) {
            throw new InvalidArgumentException('Причина или срок удержания файла некорректны.');
        }

        return DB::transaction(callback: function () use ($fileId, $until, $reason): FileData {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            $this->lock->hold(id: $fileId);
            /** @var File $file */
            $file = File::query()->lockForUpdate()->findOrFail($fileId);
            if ($file->expires_at !== null) {
                throw new LogicException('A committed tombstone cannot be retained or resurrected.');
            }
            if ($file->retention_hold_reason === 'legal_hold' && $reason !== 'legal_hold') {
                return $file->toData();
            }
            if (in_array($file->retention_hold_reason, ['academic_archive', 'legal_hold'], true) && $reason === 'investigation') {
                return $file->toData();
            }
            if ($reason === 'investigation' && $file->retention_hold_until !== null && $file->retention_hold_until > $until) {
                $until = $file->retention_hold_until;
            }

            $file->forceFill(['retention_hold_until' => $until, 'retention_hold_reason' => $reason])->save();

            return $file->toData();
        });
    }
}

<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

use Files\Domain\Models\DownloadReceipt;

final readonly class RevokeReceipt
{
    public function execute(string $receiptId): void
    {
        $receipt = DownloadReceipt::query()->find($receiptId);
        if (! $receipt instanceof DownloadReceipt || $receipt->revoked_at !== null) {
            return;
        }
        $receipt->forceFill(['revoked_at' => now()])->save();
    }
}

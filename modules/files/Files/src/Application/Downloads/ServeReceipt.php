<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

use Files\Application\Permissions\CanonicalActor;
use Files\Application\ScopeTenant;
use Files\Contracts\FileBytes;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;

/** Re-runs owner permission, accepted version/hash, expiry, and receipt freshness before any bytes leave the disk. */
final readonly class ServeReceipt
{
    public function __construct(
        private DownloadAuthorization $authorization,
        private ScopeTenant $scopes,
        private FileBytes $disk,
        private CanonicalActor $actors,
    ) {}

    public function execute(string $receiptId, string $callerService, ?string $principal): string
    {
        $receipt = DownloadReceipt::query()->find($receiptId);
        if (! $receipt instanceof DownloadReceipt || $receipt->caller_service !== $callerService) {
            throw new DownloadDenied('revoked');
        }
        if ($this->actors->accountId($principal) !== $receipt->actor_account_id) {
            throw new DownloadDenied('revoked');
        }

        return $this->scopes->run($receipt->scope_type, $receipt->scope_id, function () use ($receipt, $principal): string {
            $file = File::query()->find($receipt->file_version_id);
            if (! $file instanceof File) {
                throw new DownloadDenied('revoked');
            }
            $this->authorization->receiptStillValid($receipt, $file, $principal);
            if (! $this->disk->exists($file->storage_key)) {
                throw new DownloadDenied('revoked');
            }

            return $this->disk->get($file->storage_key);
        });
    }
}

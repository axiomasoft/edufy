<?php

declare(strict_types=1);

namespace Files\Application\Uploads;

use Carbon\CarbonImmutable;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Str;

/** Reserves an upload id. Bytes are not accepted here and no file version is created. */
final readonly class CreateUpload
{
    public const int MAX_BYTES = 32 * 1024 * 1024;

    public function execute(string $callerService, string $purpose, string $contentType, int $sizeBytes, string $sha256, string $scopeType, ?string $scopeId): UploadIntent
    {
        if ($sizeBytes < 0 || $sizeBytes > self::MAX_BYTES || strlen($contentType) > 100 || $purpose === '') {
            throw new UploadRejected('invalid');
        }

        $upload = new UploadIntent;
        $upload->forceFill([
            'id' => (string) Str::uuid7(),
            'caller_service' => $callerService,
            'purpose' => $purpose,
            'content_type' => $contentType,
            'size_bytes' => $sizeBytes,
            'sha256' => $sha256,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'expires_at' => CarbonImmutable::now('UTC')->addMinutes(15),
        ])->save();

        return $upload;
    }
}

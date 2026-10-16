<?php

declare(strict_types=1);

namespace Files\Application\Uploads;

use Carbon\CarbonImmutable;
use Files\Domain\Models\UploadIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Reserves an upload id. Bytes are not accepted here and no file version is created. */
final readonly class CreateUpload
{
    public const int MAX_BYTES = 32 * 1024 * 1024;

    public function execute(string $callerService, string $purpose, string $contentType, int $sizeBytes, string $sha256, string $scopeType, ?string $scopeId, ?string $operationId = null): UploadIntent
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Upload admission requires an independent local commit.');
        }
        if ($sizeBytes < 0 || $sizeBytes > self::MAX_BYTES || strlen($contentType) > 100 || $purpose === '') {
            throw new UploadRejected('invalid');
        }

        // The resource itself is the durable create receipt, including across owner process restarts.
        $id = $operationId ?? (string) Str::uuid7();
        $intent = [
            'caller_service' => $callerService,
            'purpose' => $purpose,
            'content_type' => $contentType,
            'size_bytes' => $sizeBytes,
            'sha256' => $sha256,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
        ];
        UploadIntent::query()->insertOrIgnore($intent + [
            'id' => $id, 'expires_at' => CarbonImmutable::now('UTC')->addMinutes(15),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $upload = UploadIntent::query()->findOrFail($id);
        foreach ($intent as $field => $value) {
            if ($upload->{$field} !== $value) {
                throw new UploadRejected('idempotency_conflict');
            }
        }

        return $upload;
    }
}

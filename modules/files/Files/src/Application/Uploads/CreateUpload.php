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

        return $this->reserve($callerService, $purpose, $contentType, $sizeBytes, $sha256, $scopeType, $scopeId, $operationId);
    }

    /** Local SQL phase; the wire registry commits this reservation and its outcome together. No bytes or queue IO. */
    public function reserve(string $callerService, string $purpose, string $contentType, int $sizeBytes, string $sha256, string $scopeType, ?string $scopeId, ?string $operationId): UploadIntent
    {
        if ($sizeBytes < 0 || $sizeBytes > self::MAX_BYTES || strlen($contentType) > 100 || $purpose === '') {
            throw new UploadRejected('invalid');
        }

        // UUID allocation remains independent of the wire's (caller, operation) idempotency key.
        $id = (string) Str::uuid7();
        $intent = [
            'caller_service' => $callerService,
            'purpose' => $purpose,
            'content_type' => $contentType,
            'size_bytes' => $sizeBytes,
            'sha256' => $sha256,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
        ];
        $receipt = fn () => UploadIntent::query()->where('caller_service', $callerService)->where('operation_id', $operationId);
        $upload = $operationId === null ? null : $receipt()->first();
        if ($upload === null && $operationId !== null) {
            // Keep receipts issued before caller namespacing. A different caller's old UUID is never adopted.
            $upload = UploadIntent::query()->whereKey($operationId)->where('caller_service', $callerService)->whereNull('operation_id')->first();
        }
        if ($upload === null) {
            UploadIntent::query()->insertOrIgnore($intent + [
                'id' => $id, 'operation_id' => $operationId, 'expires_at' => CarbonImmutable::now('UTC')->addMinutes(15),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $upload = $operationId === null ? UploadIntent::query()->findOrFail($id) : $receipt()->firstOrFail();
        }
        foreach ($intent as $field => $value) {
            if ($upload->{$field} !== $value) {
                throw new UploadRejected('idempotency_conflict');
            }
        }

        return $upload;
    }
}

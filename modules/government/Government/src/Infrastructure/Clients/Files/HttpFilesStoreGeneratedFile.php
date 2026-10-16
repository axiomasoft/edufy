<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Files;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Files\StoreGeneratedFile;
use Government\Application\Ports\Files\UploadUnavailable;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Each call is one resumable phase. Credentials and bytes live only in the active invocation. */
final readonly class HttpFilesStoreGeneratedFile implements StoreGeneratedFile
{
    private const string CAPABILITY = 'government.files.store_generated_file.store';

    /** @param Closure(string, string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function create(string $schoolId, string $purpose, string $contentType, string $sha256, int $sizeBytes, string $operationId): string
    {
        $data = $this->call('files.uploads.create', $schoolId, 'uploads.create', [
            'purpose' => $purpose, 'content_type' => $contentType, 'size_bytes' => $sizeBytes, 'sha256' => $sha256,
        ], $operationId);

        return $data['upload_id'];
    }

    public function write(string $fileId, string $bytes): void
    {
        $this->outsideTransaction();
        $status = $this->client->postBytes('/internal/v1/uploads/'.$fileId.'/bytes', $bytes);
        if ($status === 404) {
            throw new UploadUnavailable;
        }
        if ($status !== 204) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'bytes:'.$status);
        }
    }

    public function scan(string $schoolId, string $fileId, string $operationId): array
    {
        return $this->call('files.scans.status', $schoolId, 'scans.status', ['file_version_id' => $fileId], $operationId);
    }

    public function attach(string $schoolId, string $fileId, string $attachableType, string $attachableId, string $actorCredential, string $operationId): void
    {
        $result = $this->call('files.attach_file.attach', $schoolId, 'attach_file.attach', [
            'file_id' => $fileId, 'attachable_type' => $attachableType, 'attachable_id' => $attachableId,
        ], $operationId, $actorCredential);
        if ($result['id'] !== $fileId || $result['school_id'] !== $schoolId || $result['attachable_type'] !== $attachableType
            || $result['attachable_id'] !== $attachableId || $result['scan_status'] !== 'clean') {
            throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'binding_mismatch');
        }
    }

    private function call(string $operation, string $schoolId, string $purpose, array $payload, string $operationId, ?string $actor = null): array
    {
        $this->outsideTransaction();
        $base = ($this->context)($schoolId, $purpose, $actor);
        $result = $this->client->call($operation, $payload, new CallContext($operationId, $base->correlationId, $base->scope, $actor));
        if (! $result->ok()) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }

        return $result->data['result'];
    }

    private function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Export IO refuses an ambient transaction.');
        }
    }
}

<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Files;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Files\StoreGeneratedFile;

/** C2.2: files.uploads.create, the byte intake and files.attach_file.attach (school scope: the export's school). */
final readonly class HttpFilesStoreGeneratedFile implements StoreGeneratedFile
{
    private const string CAPABILITY = 'government.files.store_generated_file.store';

    /** @param Closure(string, string, ?string): CallContext $context school id, purpose, actor credential */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function store(string $schoolId, string $purpose, string $contentType, string $bytes, string $attachableType, string $attachableId, string $actorCredential): string
    {
        $created = $this->client->call('files.uploads.create', [
            'purpose' => $purpose,
            'content_type' => $contentType,
            'size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
        ], ($this->context)($schoolId, 'uploads.create', null));
        $uploadId = $created->ok() && is_array($created->data) ? ($created->data['result']['upload_id'] ?? null) : null;
        if (! is_string($uploadId) || $uploadId === '') {
            throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'wire:'.($created->error?->value ?? 'contract_violation').':'.$created->outcome->value);
        }
        $status = $this->client->postBytes('/internal/v1/uploads/'.$uploadId.'/bytes', $bytes);
        if ($status !== 204) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'bytes:'.$status);
        }
        $attached = $this->client->call('files.attach_file.attach', [
            'file_id' => $uploadId,
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
        ], ($this->context)($schoolId, 'attach_file.attach', $actorCredential));
        if (! $attached->ok()) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'wire:'.$attached->error?->value.':'.$attached->outcome->value);
        }

        return $uploadId;
    }
}

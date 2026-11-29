<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Clients\Files;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Ramsey\Uuid\Uuid;

final readonly class HttpFilesArchiveAttachments implements ArchiveAttachments
{
    public const string ARCHIVE = 'files.archive_attachments.archive';

    public const string ARCHIVE_FILE = 'files.archive_attachments.archive_file_if_archived';

    public const string RELEASE = 'files.archive_attachments.release_expired';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function archive(string $attachableType, string $attachableId, ?string $idempotencyKey = null): void
    {
        $context = ($this->context)('archive_attachments.archive');
        if ($idempotencyKey !== null) {
            $context = new CallContext(
                Uuid::uuid5(Uuid::NAMESPACE_OID, $idempotencyKey)->toString(),
                $context->correlationId,
                $context->scope,
                $context->actorCredential,
                $context->causationId,
                $context->expectedRevision,
                $context->reason,
            );
        }

        $this->must($this->client->call(self::ARCHIVE, [
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
        ], $context), 'school.files.archive_attachments.archive');
    }

    public function releaseExpired(string $attachableType, string $attachableId): bool
    {
        $result = $this->client->call(self::RELEASE, [
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
        ], ($this->context)('archive_attachments.release_expired'));
        $this->must($result, 'school.files.archive_attachments.releaseExpired');

        return ($result->data['result'] ?? null) === true;
    }

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool
    {
        $result = $this->client->call(self::ARCHIVE_FILE, [
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
            'file_id' => $fileId,
        ], ($this->context)('archive_attachments.archive_file_if_archived'));
        $this->must($result, 'school.files.archive_attachments.archiveFileIfArchived');

        return ($result->data['result'] ?? null) === true;
    }

    private function must(WireResult $result, string $capability): void
    {
        if (! $result->ok()) {
            throw new CapabilityUnavailable($capability, 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
    }
}

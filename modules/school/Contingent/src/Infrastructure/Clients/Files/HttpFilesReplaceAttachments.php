<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Files;

use Closure;
use Contingent\Application\Ports\Files\ReplaceAttachments;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

final readonly class HttpFilesReplaceAttachments implements ReplaceAttachments
{
    public const string OPERATION = 'files.replace_attachments.replace';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        $result = $this->client->call(self::OPERATION, [
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
            'file_ids' => array_values($fileIds),
        ], ($this->context)('replace_attachments.replace'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable('school.files.replace_attachments.replace', 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
    }
}

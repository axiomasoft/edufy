<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Files;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Files\ReplaceAttachments;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class HttpFilesReplaceAttachments implements ReplaceAttachments
{
    public const string OPERATION = 'files.replace_attachments.replace';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function replace(string $attachableType, string $attachableId, array $fileIds): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Files replacement HTTP requires a call outside a transaction.');
        }
        $result = $this->client->call(self::OPERATION, [
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
            'file_ids' => array_values($fileIds),
        ], ($this->context)('replace_attachments.replace'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable('government.files.replace_attachments.replace', 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
    }
}

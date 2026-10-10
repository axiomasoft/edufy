<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Clients\Files;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Journal\Application\Ports\Files\HasAttachment;

final readonly class HttpFilesHasAttachment implements HasAttachment
{
    public const string OPERATION = 'files.has_attachment.has_attachment';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function hasAttachment(string $attachableType, string $attachableId): bool
    {
        $result = $this->client->call(self::OPERATION, [
            'attachable_type' => $attachableType,
            'attachable_id' => $attachableId,
        ], ($this->context)('has_attachment.has_attachment'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable('school.files.has_attachment.hasAttachment', 'files', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }

        return ($result->data['result'] ?? null) === true;
    }
}

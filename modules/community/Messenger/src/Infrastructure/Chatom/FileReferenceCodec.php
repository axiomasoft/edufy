<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\ProjectsPublicNode;
use Chatom\Documents\Exceptions\NodePayloadException;

final class FileReferenceCodec implements NodeCodec, ProjectsPublicNode
{
    public const string SLUG = 'edufy.file-ref';

    public const string FALLBACK = '[File]';

    public function decode(array $data): MessageNodePayload
    {
        return FileReferencePayload::fromArray($data);
    }

    public function encode(MessageNodePayload $payload): array
    {
        return $this->decode($payload->toArray())->toArray();
    }

    public function publicAttributes(array $attrs): array
    {
        return ['ext' => self::SLUG, 'instanceId' => is_string($attrs['instanceId'] ?? null) ? $attrs['instanceId'] : '',
            'version' => is_int($attrs['version'] ?? null) ? $attrs['version'] : 1, 'fallbackText' => self::FALLBACK, 'data' => []];
    }

    /** @param array<string, mixed> $attrs */
    public static function payload(array $attrs): FileReferencePayload
    {
        if (($attrs['ext'] ?? null) !== self::SLUG || ($attrs['version'] ?? null) !== 1
            || ($attrs['fallbackText'] ?? null) !== self::FALLBACK || ($attrs['disclosure'] ?? null) !== 'owner'
            || ! is_string($attrs['instanceId'] ?? null) || $attrs['instanceId'] === '' || ! is_array($attrs['data'] ?? null)
            || array_diff(array_keys($attrs), ['ext', 'instanceId', 'version', 'fallbackText', 'data', 'disclosure']) !== []) {
            throw new NodePayloadException('invalid_file_reference');
        }

        return FileReferencePayload::fromArray($attrs['data']);
    }
}

<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;

final class FileReferenceDocument
{
    /** @param array<array-key, mixed>|null $attachments
     * @return list<array{file_id: string}> */
    public static function normalize(?array $attachments): array
    {
        $attachments ??= [];

        if (! array_is_list($attachments) || count($attachments) > 10) {
            throw new NodePayloadException('invalid_file_references');
        }
        $refs = [];
        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                throw new NodePayloadException('invalid_file_references');
            }
            $ref = FileReferencePayload::fromArray($attachment);

            if (isset($refs[$ref->fileId])) {
                throw new NodePayloadException('duplicate_file_reference');
            }
            $refs[$ref->fileId] = $ref->toArray();
        }

        return array_values($refs);
    }

    /** @param list<array{file_id: string}> $attachments */
    public static function make(string $body, array $attachments): MessageDocument
    {
        $plain = MessageDocument::fromPlainText($body);
        $content = $plain->content;
        foreach (self::normalize($attachments) as $index => $reference) {
            $content[] = ['type' => 'extension', 'attrs' => ['ext' => FileReferenceCodec::SLUG,
                'instanceId' => 'file-'.$index, 'version' => 1, 'fallbackText' => FileReferenceCodec::FALLBACK,
                'data' => $reference, 'disclosure' => 'owner']];
        }

        return new MessageDocument(schemaVersion: $plain->schemaVersion, content: $content);
    }
}

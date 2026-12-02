<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use InvalidArgumentException;
use Messenger\Domain\Support\FileReferences;

final class FileReferenceDocument
{
    /** @param array<array-key, mixed>|null $attachments
     * @return list<array{file_id: string}> */
    public static function normalize(?array $attachments): array
    {
        try {
            return FileReferences::normalize($attachments ?? []);
        } catch (InvalidArgumentException $exception) {
            throw new NodePayloadException($exception->getMessage());
        }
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

<?php

declare(strict_types=1);

namespace Messenger\Domain\Support;

use InvalidArgumentException;

final class FileReferences
{
    /**
     * @param  array<array-key, mixed>  $attachments
     * @return list<array{file_id: string}>
     */
    public static function normalize(array $attachments): array
    {
        if (! array_is_list($attachments) || count($attachments) > 10) {
            throw new InvalidArgumentException('invalid_file_references');
        }

        $refs = [];
        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                throw new InvalidArgumentException('invalid_file_references');
            }
            $fileId = self::fileId($attachment);
            if (isset($refs[$fileId])) {
                throw new InvalidArgumentException('duplicate_file_reference');
            }
            $refs[$fileId] = ['file_id' => $fileId];
        }

        return array_values($refs);
    }

    /** @param array<array-key, mixed> $attachment */
    public static function fileId(array $attachment): string
    {
        if (array_keys($attachment) !== ['file_id'] || ! is_string($attachment['file_id'])
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $attachment['file_id']) !== 1) {
            throw new InvalidArgumentException('invalid_file_reference');
        }

        return $attachment['file_id'];
    }
}

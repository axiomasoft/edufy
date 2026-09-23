<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Data\Attachments\AttachmentData;
use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Models\Messages\Message;
use Platform\Domain\Models\ModelSnapshot;
use ValueError;

/**
 * Host messenger attachment payloads use the Chatom HTTP API shape; this mapper is the
 * single conversion point to {@see AttachmentData} and back for history / held queue.
 */
final class HostChatomAttachmentMapper
{
    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     * @return list<AttachmentData>
     */
    public function toAttachmentDataList(?array $attachments): array
    {
        if ($attachments === null || $attachments === []) {
            return [];
        }

        $mapped = [];

        foreach ($attachments as $index => $attachment) {
            $mapped[] = $this->toAttachmentData(attachment: ModelSnapshot::assertStringKeys($attachment), index: (int) $index);
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $attachment
     */
    public function toAttachmentData(array $attachment, int $index = 0): AttachmentData
    {
        if (! array_key_exists('type', $attachment) || ! array_key_exists('url', $attachment)) {
            throw new \InvalidArgumentException(
                "Messenger attachment at index {$index} must include type and url (Chatom API shape)."
            );
        }

        $sizeBytes = $attachment['size_bytes'] ?? $attachment['sizeBytes'] ?? null;

        if ($sizeBytes === null) {
            throw new \InvalidArgumentException(
                "Messenger attachment at index {$index} must include size_bytes."
            );
        }

        if (! is_int($sizeBytes) && ! (is_numeric($sizeBytes) && (int) $sizeBytes == $sizeBytes)) {
            throw new \InvalidArgumentException(
                "Messenger attachment at index {$index} requires integer size_bytes."
            );
        }

        $rawType = $attachment['type'];
        if (! $rawType instanceof AttachmentType && ! is_string($rawType)) {
            throw new \InvalidArgumentException(
                "Messenger attachment at index {$index} requires string type."
            );
        }
        try {
            $type = $rawType instanceof AttachmentType
                ? $rawType
                : AttachmentType::from($rawType);
        } catch (ValueError) {
            throw new \InvalidArgumentException(
                "Messenger attachment at index {$index} has unsupported type [{$rawType}]."
            );
        }

        $url = $attachment['url'];
        if (! is_string($url)) {
            throw new \InvalidArgumentException("Messenger attachment at index {$index} requires string url.");
        }

        $meta = $attachment['meta'] ?? [];

        return new AttachmentData(
            type: $type,
            url: $url,
            sizeBytes: (int) $sizeBytes,
            name: isset($attachment['name']) && is_string($attachment['name']) ? $attachment['name'] : null,
            meta: is_array($meta) ? ModelSnapshot::assertStringKeys($meta) : [],
        );
    }

    /**
     * @param  AttachmentData|array{type: string, url: string, size_bytes: int, name: ?string, meta: array<string, mixed>}  $attachment
     * @return array{type: string, url: string, size_bytes: int, name: ?string, meta: array<string, mixed>}
     */
    public function toHostArray(AttachmentData|array $attachment): array
    {
        if ($attachment instanceof AttachmentData) {
            return [
                'type' => $attachment->type->value,
                'url' => $attachment->url,
                'size_bytes' => $attachment->sizeBytes,
                'name' => $attachment->name,
                'meta' => $attachment->meta,
            ];
        }

        return $attachment;
    }

    /**
     * @return list<array{type: string, url: string, size_bytes: int, name: ?string, meta: array<string, mixed>}>
     */
    public function fromMessage(Message $message): array
    {
        $message->loadMissing(relations: 'attachments');

        $hostAttachments = [];

        foreach ($message->attachments as $stored) {
            $meta = $stored->meta ?? [];
            $hostAttachments[] = [
                'type' => $stored->type->value,
                'url' => $stored->url,
                'size_bytes' => ModelSnapshot::intFromScalar($stored->size_bytes),
                'name' => $stored->name,
                'meta' => ModelSnapshot::assertStringKeys($meta),
            ];
        }

        return $hostAttachments;
    }
}

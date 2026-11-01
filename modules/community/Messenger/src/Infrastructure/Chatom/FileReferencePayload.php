<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Exceptions\NodePayloadException;

final readonly class FileReferencePayload implements MessageNodePayload
{
    private function __construct(public string $fileId) {}

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (array_keys($data) !== ['file_id'] || ! is_string($data['file_id'])
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $data['file_id']) !== 1) {
            throw new NodePayloadException('invalid_file_reference');
        }

        return new self($data['file_id']);
    }

    /** @return array{file_id: string} */
    public function toArray(): array
    {
        return ['file_id' => $this->fileId];
    }

    public function rules(): array
    {
        return ['file_id' => ['required', 'uuid']];
    }
}

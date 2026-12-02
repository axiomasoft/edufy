<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Exceptions\NodePayloadException;
use InvalidArgumentException;
use Messenger\Domain\Support\FileReferences;

final readonly class FileReferencePayload implements MessageNodePayload
{
    private function __construct(public string $fileId) {}

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        try {
            return new self(FileReferences::fileId($data));
        } catch (InvalidArgumentException $exception) {
            throw new NodePayloadException($exception->getMessage());
        }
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

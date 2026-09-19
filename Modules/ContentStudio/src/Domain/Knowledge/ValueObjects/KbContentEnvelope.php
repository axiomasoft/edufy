<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\ValueObjects;

use InvalidArgumentException;

final readonly class KbContentEnvelope
{
    /**
     * @param  list<array{kind: string, body: mixed}>  $sections
     */
    public function __construct(
        public int $schemaVersion,
        public array $sections,
    ) {}

    /** @param  array<string, mixed>  $value */
    public static function fromArray(array $value): self
    {
        if (! array_key_exists('schema_version', $value)) {
            throw new InvalidArgumentException('KB content envelope requires schema_version.');
        }

        if (! is_int($value['schema_version'])) {
            throw new InvalidArgumentException('KB content envelope schema_version must be an integer.');
        }

        if (! array_key_exists('sections', $value) || ! is_array($value['sections'])) {
            throw new InvalidArgumentException('KB content envelope requires sections array.');
        }

        $sections = [];
        foreach ($value['sections'] as $index => $section) {
            if (! is_array($section) || ! isset($section['kind']) || ! is_string($section['kind']) || $section['kind'] === '') {
                throw new InvalidArgumentException("KB content section at index {$index} requires non-empty kind.");
            }

            if (! array_key_exists('body', $section)) {
                throw new InvalidArgumentException("KB content section at index {$index} requires body.");
            }

            $sections[] = ['kind' => $section['kind'], 'body' => $section['body']];
        }

        return new self(schemaVersion: $value['schema_version'], sections: $sections);
    }

    /** @return array{schema_version: int, sections: list<array{kind: string, body: mixed}>} */
    public function toArray(): array
    {
        return ['schema_version' => $this->schemaVersion, 'sections' => $this->sections];
    }

    /** @param  array<string, mixed>|null  $value */
    public static function assertValid(?array $value): void
    {
        if ($value === null) {
            throw new InvalidArgumentException('KB content envelope is required.');
        }

        self::fromArray($value);
    }
}

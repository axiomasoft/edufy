<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\ValueObjects;

use InvalidArgumentException;

final readonly class KbContentEnvelope
{
    public const MAX_STUDENT_SECTION_INDEX = 255;

    public const MAX_STUDENT_PASSAGE_BYTES = 4096;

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

    /** Select one explicitly student-safe section without changing its locator or text. */
    public function studentPassage(int $sectionIndex): ?string
    {
        if ($this->schemaVersion !== 1 || $sectionIndex < 0 || $sectionIndex > self::MAX_STUDENT_SECTION_INDEX) {
            return null;
        }

        $section = $this->sections[$sectionIndex] ?? null;
        $body = is_array($section) ? ($section['body'] ?? null) : null;

        if (($section['kind'] ?? null) !== 'student_safe' || ! is_string($body) || trim($body) === ''
            || strlen($body) > self::MAX_STUDENT_PASSAGE_BYTES || ! mb_check_encoding($body, 'UTF-8')) {
            return null;
        }

        return $body;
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

<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\ValueObjects;

use ContentStudio\Domain\Knowledge\Enums\KbAuthorRole;
use InvalidArgumentException;

final readonly class SourceAuthors
{
    /** @param list<array{name: string, role: string, death_year?: int|null, wwii_participant?: bool|null, posthumously_rehabilitated?: bool|null}> $authors */
    public function __construct(public array $authors) {}

    /** @param list<array<string, mixed>>|null $value */
    public static function fromArray(?array $value): self
    {
        if ($value === null) {
            return new self(authors: []);
        }

        $authors = [];
        foreach ($value as $index => $author) {
            if (! isset($author['name']) || ! is_string($author['name']) || $author['name'] === '') {
                throw new InvalidArgumentException("KB source author at index {$index} requires a non-empty name.");
            }

            if (! isset($author['role']) || ! is_string($author['role']) || KbAuthorRole::tryFrom($author['role']) === null) {
                throw new InvalidArgumentException("KB source author at index {$index} requires a valid role.");
            }

            $deathYear = $author['death_year'] ?? null;
            if ($deathYear !== null && ! is_int($deathYear)) {
                throw new InvalidArgumentException("KB source author at index {$index} death_year must be an integer.");
            }

            $wwiiParticipant = $author['wwii_participant'] ?? null;
            if ($wwiiParticipant !== null && ! is_bool($wwiiParticipant)) {
                throw new InvalidArgumentException("KB source author at index {$index} wwii_participant must be a boolean.");
            }

            $posthumouslyRehabilitated = $author['posthumously_rehabilitated'] ?? null;
            if ($posthumouslyRehabilitated !== null && ! is_bool($posthumouslyRehabilitated)) {
                throw new InvalidArgumentException("KB source author at index {$index} posthumously_rehabilitated must be a boolean.");
            }

            $authors[] = [
                'name' => $author['name'],
                'role' => $author['role'],
                'death_year' => $deathYear,
                'wwii_participant' => $wwiiParticipant,
                'posthumously_rehabilitated' => $posthumouslyRehabilitated,
            ];
        }

        return new self(authors: $authors);
    }

    /** @return list<array{name: string, role: string, death_year?: int|null, wwii_participant?: bool|null, posthumously_rehabilitated?: bool|null}> */
    public function toArray(): array
    {
        return $this->authors;
    }

    /** @param list<array<string, mixed>>|null $value */
    public static function assertValid(?array $value): void
    {
        self::fromArray($value);
    }
}

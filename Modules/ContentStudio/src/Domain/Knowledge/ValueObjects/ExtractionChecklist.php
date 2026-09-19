<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\ValueObjects;

use InvalidArgumentException;

final readonly class ExtractionChecklist
{
    public function __construct(
        public bool $ownWords,
        public bool $ownExamples,
        public bool $ownTypology,
        public bool $multiSourceSynthesis,
        public bool $noSourceStructureReproduction,
    ) {}

    /** @param array<string, mixed>|null $value */
    public static function fromArray(?array $value): ?self
    {
        if ($value === null) {
            return null;
        }

        foreach (['own_words', 'own_examples', 'own_typology', 'multi_source_synthesis', 'no_source_structure_reproduction'] as $key) {
            if (! array_key_exists($key, $value) || ! is_bool($value[$key])) {
                throw new InvalidArgumentException("Extraction checklist requires boolean {$key}.");
            }
        }

        return new self(
            ownWords: $value['own_words'],
            ownExamples: $value['own_examples'],
            ownTypology: $value['own_typology'],
            multiSourceSynthesis: $value['multi_source_synthesis'],
            noSourceStructureReproduction: $value['no_source_structure_reproduction'],
        );
    }

    public function isComplete(): bool
    {
        return $this->ownWords
            && $this->ownExamples
            && $this->ownTypology
            && $this->multiSourceSynthesis
            && $this->noSourceStructureReproduction;
    }

    /** @return array<string, bool> */
    public function toArray(): array
    {
        return [
            'own_words' => $this->ownWords,
            'own_examples' => $this->ownExamples,
            'own_typology' => $this->ownTypology,
            'multi_source_synthesis' => $this->multiSourceSynthesis,
            'no_source_structure_reproduction' => $this->noSourceStructureReproduction,
        ];
    }

    /** @param array<string, mixed>|null $value */
    public static function assertValid(?array $value): void
    {
        if ($value === null) {
            return;
        }

        self::fromArray($value);
    }
}

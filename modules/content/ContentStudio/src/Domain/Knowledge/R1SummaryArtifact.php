<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge;

use DomainException;
use Illuminate\Support\Str;
use Normalizer;
use SensitiveParameter;

final readonly class R1SummaryArtifact
{
    private const int WINDOW = 12;

    /** @param list<string> $atomicGroups */
    public function __construct(
        public string $tenantScope,
        public string $audienceProof,
        public string $sourceId,
        public int $sourceRev,
        #[SensitiveParameter] string $source,
        public string $text,
        public array $atomicGroups,
    ) {
        $scope = explode(':', $tenantScope, 2);
        if (! in_array($scope[0], ['school', 'private'], true) || ! Str::isUuid($scope[1] ?? '')
            || trim($audienceProof) === '' || trim($sourceId) === '' || $sourceRev < 1) {
            throw new DomainException('Missing R1 provenance.');
        }
        self::assertNoVerbatimOverlap($source, $text);
        foreach ($atomicGroups as $group) {
            if ($group === '' || ! str_contains($text, $group)) {
                throw new DomainException('Atomic span is outside the R1 summary.');
            }
        }
    }

    public static function assertNoVerbatimOverlap(#[SensitiveParameter] string $source, #[SensitiveParameter] string $summary): void
    {
        $windows = array_fill_keys(iterator_to_array(self::windows($summary)), true);
        foreach (self::windows($source) as $window) {
            if (isset($windows[$window])) {
                throw new DomainException('Verbatim overlap in R1 summary.');
            }
        }
    }

    /** @return \Generator<int, string> */
    private static function windows(#[SensitiveParameter] string $text): \Generator
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);
        if ($normalized === false) {
            throw new DomainException('Invalid Unicode in source or summary.');
        }
        $text = mb_strtolower($normalized, 'UTF-8');
        if (! preg_match_all('/[\p{L}\p{M}\p{N}]+|\p{S}/u', $text, $matches)) {
            throw new DomainException('Missing or invalid source or summary.');
        }
        for ($i = 0; $i + self::WINDOW <= count($matches[0]); $i++) {
            yield implode(' ', array_slice($matches[0], $i, self::WINDOW));
        }
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\KnowKit;

use DomainException;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Build-time only. Neither the source nor its token windows enter the retrieval index. */
final class R1VerbatimOverlapGate
{
    private const int WINDOW = 12;

    public static function check(#[SensitiveParameter] string $source, #[SensitiveParameter] string $summary): void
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
        if (! preg_match_all('/[\p{L}\p{M}\p{N}]+|\p{S}/u', $text, $matches)) {
            throw new DomainException('Missing or invalid source or summary.');
        }
        for ($i = 0; $i + self::WINDOW <= count($matches[0]); ++$i) {
            yield implode(' ', array_slice($matches[0], $i, self::WINDOW));
        }
    }

    /**
     * @param list<string>|null $atomicGroups Reviewed condition + formula spans.
     * Without reviewed boundaries the entire digest is indivisible.
     */
    public static function build(string $tenantScope, string $audienceProof, string $sourceId, int $sourceRev,
        #[SensitiveParameter] string $source, string $summary, ?array $atomicGroups = null): R1SummaryArtifact
    {
        return new R1SummaryArtifact($tenantScope, $audienceProof, $sourceId, $sourceRev, $source, $summary, $atomicGroups ?? [$summary]);
    }
}

/** Only the build gate loads this type. All construction paths enforce overlap checking. */
final readonly class R1SummaryArtifact
{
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
        R1VerbatimOverlapGate::check($source, $text);
        foreach ($atomicGroups as $group) {
            if ($group === '' || ! str_contains($text, $group)) {
                throw new DomainException('Atomic span is outside the R1 summary.');
            }
        }
    }
}

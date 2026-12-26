<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\KnowKit;

use ContentStudio\Domain\Knowledge\R1SummaryArtifact;
use SensitiveParameter;

/** Build-time only. Neither the source nor its token windows enter the retrieval index. */
final class R1VerbatimOverlapGate
{
    public static function check(#[SensitiveParameter] string $source, #[SensitiveParameter] string $summary): void
    {
        R1SummaryArtifact::assertNoVerbatimOverlap($source, $summary);
    }

    /**
     * @param  list<string>|null  $atomicGroups  Reviewed condition + formula spans.
     *                                           Without reviewed boundaries the entire digest is indivisible.
     */
    public static function build(string $tenantScope, string $audienceProof, string $sourceId, int $sourceRev,
        #[SensitiveParameter] string $source, string $summary, ?array $atomicGroups = null): R1SummaryArtifact
    {
        return new R1SummaryArtifact($tenantScope, $audienceProof, $sourceId, $sourceRev, $source, $summary, $atomicGroups ?? [$summary]);
    }
}

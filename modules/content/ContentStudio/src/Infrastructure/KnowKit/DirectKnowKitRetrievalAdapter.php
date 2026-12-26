<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\KnowKit;

use ContentStudio\Domain\Knowledge\R1SummaryArtifact;
use ContentStudio\Domain\Knowledge\SummaryOnlyPassage;

final readonly class DirectKnowKitRetrievalAdapter
{
    private const string RESOLUTION_TIER_CLASS = 'KnowKit\\Domain\\Layers\\ResolutionTier';

    public function __construct(private bool $enabled, private AtomicFormulaGraphemeGuard $guard) {}

    /**
     * The owner supplies current scope and proof, and verifies the indexed source revision
     * before ranking and once more before disclosure. No full-text index is accepted.
     *
     * @param  iterable<?R1SummaryArtifact>  $summaryIndex
     * @param  callable(string, int): ?object  $currentGrant
     * @return list<array{source_id:string, source_rev:int, emitted_rung:string, text:string}>
     */
    public function search(string $tenantScope, string $audienceProof, string $query, iterable $summaryIndex,
        callable $currentGrant, int $k, int $maxGraphemes): array
    {
        if (! $this->enabled || $k < 1 || $maxGraphemes < 1 || trim($query) === '' || ! enum_exists(self::RESOLUTION_TIER_CLASS)) {
            return [];
        }

        $r1Digest = constant(self::RESOLUTION_TIER_CLASS.'::R1Digest');
        $needle = mb_strtolower(trim($query));
        $ranked = [];
        foreach ($summaryIndex as $artifact) {
            $passage = SummaryOnlyPassage::fromIndex($artifact);
            if ($passage === null || $passage->summary->tenantScope !== $tenantScope
                || ! hash_equals($passage->summary->audienceProof, $audienceProof)) {
                continue;
            }

            $row = $passage->summary;
            if (! $currentGrant($row->sourceId, $row->sourceRev)?->allowsTier($r1Digest)) {
                continue;
            }

            $score = mb_substr_count(mb_strtolower($row->text), $needle);
            $ranked[] = [$score, $row];
        }
        usort($ranked, static fn (array $a, array $b): int => $b[0] <=> $a[0] ?: strcmp($a[1]->sourceId, $b[1]->sourceId));

        $hits = [];
        foreach (array_slice($ranked, 0, $k) as [, $row]) {
            if (! $currentGrant($row->sourceId, $row->sourceRev)?->allowsTier($r1Digest)) {
                continue;
            }
            $text = $this->guard->truncate($row->text, $maxGraphemes, $row->atomicGroups);
            if (trim($text) !== '' && strlen($text) <= 4096) {
                $hits[] = ['source_id' => $row->sourceId, 'source_rev' => $row->sourceRev,
                    'emitted_rung' => $r1Digest->value, 'text' => $text];
            }
        }

        return $hits;
    }
}

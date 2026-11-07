<?php

declare(strict_types=1);

namespace ContentStudio\Contracts\KnowKit;

interface KnowKitBookExtractionPort
{
    /**
     * @param  array<string, mixed>  $command
     * @return list<KnowKitExtractionFragment>
     */
    public function extractAndReviewBook(array $command): array;

    /**
     * @param  array<string, mixed>  $command
     */
    public function releaseCorpus(array $command): KnowKitCorpusReleaseReceipt;

    /**
     * @param  array<string, mixed>  $command
     */
    public function invalidateCorpus(array $command): KnowKitCorpusReleaseReceipt;
}

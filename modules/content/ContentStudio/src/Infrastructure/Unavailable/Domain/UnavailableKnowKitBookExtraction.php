<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable\Domain;

use ContentStudio\Contracts\KnowKit\KnowKitBookExtractionPort;
use ContentStudio\Contracts\KnowKit\KnowKitCorpusReleaseReceipt;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

final readonly class UnavailableKnowKitBookExtraction implements KnowKitBookExtractionPort
{
    public function extractAndReviewBook(array $command): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('KnowKit book extraction must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.knowkit.book_extraction',
            'knowkit',
            'qualified_extraction_capability_unavailable',
        );
    }

    public function releaseCorpus(array $command): KnowKitCorpusReleaseReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('KnowKit corpus release must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.knowkit.corpus_release',
            'knowkit',
            'qualified_extraction_capability_unavailable',
        );
    }

    public function invalidateCorpus(array $command): KnowKitCorpusReleaseReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('KnowKit corpus invalidation must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.knowkit.corpus_invalidation',
            'knowkit',
            'qualified_knowledge_retrieval_capability_unavailable',
        );
    }
}

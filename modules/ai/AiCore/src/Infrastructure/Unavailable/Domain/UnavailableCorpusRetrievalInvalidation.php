<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Corpus\CorpusRetrievalInvalidationPort;
use AiCore\Contracts\Corpus\CorpusRetrievalReceipt;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;

final readonly class UnavailableCorpusRetrievalInvalidation implements CorpusRetrievalInvalidationPort
{
    public function retrieveGroundedPassage(array $query): CorpusRetrievalReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('AiCore corpus retrieval must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'ai.corpus.retrieval_invalidation',
            'content',
            'qualified_knowledge_retrieval_capability_unavailable',
        );
    }

    public function invalidateDerivativeAndCacheLineage(array $command): CorpusRetrievalReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('AiCore corpus invalidation must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'ai.corpus.retrieval_invalidation',
            'content',
            'qualified_knowledge_retrieval_capability_unavailable',
        );
    }
}

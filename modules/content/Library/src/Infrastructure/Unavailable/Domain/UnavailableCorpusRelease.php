<?php

declare(strict_types=1);

namespace Library\Infrastructure\Unavailable\Domain;

use DomainException;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Library\Contracts\CorpusReleasePort;
use Library\Contracts\CorpusReleaseSnapshot;

final readonly class UnavailableCorpusRelease implements CorpusReleasePort
{
    public function publishReviewedCorpus(array $command): CorpusReleaseSnapshot
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Library corpus release publish must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.library.corpus_release',
            'library',
            'qualified_knowledge_retrieval_capability_unavailable',
        );
    }

    public function resolveReadableFragment(array $query): ?array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Library corpus fragment resolution must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.library.corpus_resolve',
            'library',
            'qualified_knowledge_retrieval_capability_unavailable',
        );
    }

    public function invalidateCorpusRelease(array $command): CorpusReleaseSnapshot
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Library corpus invalidation must not run inside an active SQL transaction.');
        }

        throw new CapabilityUnavailable(
            'content.library.corpus_invalidate',
            'library',
            'qualified_knowledge_retrieval_capability_unavailable',
        );
    }
}

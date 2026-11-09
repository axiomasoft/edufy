<?php

declare(strict_types=1);

namespace AiCore\Contracts\Corpus;

interface CorpusRetrievalInvalidationPort
{
    /**
     * @param  array<string, mixed>  $query
     */
    public function retrieveGroundedPassage(array $query): CorpusRetrievalReceipt;

    /**
     * @param  array<string, mixed>  $command
     */
    public function invalidateDerivativeAndCacheLineage(array $command): CorpusRetrievalReceipt;
}

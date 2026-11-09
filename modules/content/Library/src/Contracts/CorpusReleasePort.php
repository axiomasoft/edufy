<?php

declare(strict_types=1);

namespace Library\Contracts;

interface CorpusReleasePort
{
    /**
     * @param  array<string, mixed>  $command
     */
    public function publishReviewedCorpus(array $command): CorpusReleaseSnapshot;

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    public function resolveReadableFragment(array $query): ?array;

    /**
     * @param  array<string, mixed>  $command
     */
    public function invalidateCorpusRelease(array $command): CorpusReleaseSnapshot;
}

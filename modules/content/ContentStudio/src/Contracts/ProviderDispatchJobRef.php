<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class ProviderDispatchJobRef
{
    public function __construct(
        public string $jobId,
        public string $aiTaskId,
        public string $providerAdapter,
        public string $jobType,
    ) {}
}

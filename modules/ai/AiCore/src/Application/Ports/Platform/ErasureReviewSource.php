<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ErasureReviewSource (owner: platform); owner protocol integration pending. */
interface ErasureReviewSource
{
    /** @return list<array{id: string, requested_at: string}> */
    public function requests(string $studentId): array;
}

<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ErasureReviewSource (owner: platform); disposition pending:B4.2 (A2.4). */
interface ErasureReviewSource
{
    /** @return list<array{id: string, requested_at: string}> */
    public function requests(string $studentId): array;
}

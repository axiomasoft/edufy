<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface ErasureReviewSource
{
    /** @return list<array{id: string, requested_at: string}> */
    public function requests(string $studentId): array;
}

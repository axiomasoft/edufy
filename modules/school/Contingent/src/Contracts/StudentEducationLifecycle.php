<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface StudentEducationLifecycle
{
    /** @return list<array{start:string,end:string|null}> Half-open academic leave intervals in the current school. */
    public function leaves(string $studentId): array;

    /** Last completed school episode, only when no active episode remains. */
    public function completedOn(string $studentId): ?string;
}

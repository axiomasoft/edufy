<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lessons;

/**
 * SB5: Complete-solution policy port (universal Socratic floor).
 */
interface CompleteSolutionPolicyPort
{
    public function assertModePermitted(string $mode, string $branch, ?string $schoolId): void;
}

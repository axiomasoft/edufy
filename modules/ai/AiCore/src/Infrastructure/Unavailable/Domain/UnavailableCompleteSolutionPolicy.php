<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableCompleteSolutionPolicy implements CompleteSolutionPolicyPort
{
    public function assertModePermitted(string $mode, string $branch, ?string $schoolId): void
    {
        throw new CapabilityUnavailable(
            'ai.lessons.complete_solution_policy',
            'ai',
            'sb5_complete_solution_policy_unavailable',
        );
    }
}

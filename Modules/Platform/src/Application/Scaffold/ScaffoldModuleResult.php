<?php

declare(strict_types=1);

namespace Platform\Application\Scaffold;

final readonly class ScaffoldModuleResult
{
    /**
     * @param  list<string>  $remainingSteps
     */
    public function __construct(
        public string $name,
        public string $modulePath,
        public array $remainingSteps,
    ) {}
}

<?php

declare(strict_types=1);

namespace AiCore\Contracts;

use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Contracts\Enums\AgentContour;
use AiCore\Contracts\Enums\AgentSideEffect;

final readonly class AgentDefinition
{
    /**
     * @param  list<string>  $subjectTypes
     */
    public function __construct(
        public string $code,
        public AgentAutonomy $autonomyFloor,
        public bool $confirmRequired,
        public AgentSideEffect $sideEffect,
        public string $capabilitySlug,
        public string $entitlementSlug,
        public AgentContour $contour,
        public array $subjectTypes,
        public bool $hardFloor,
        public string $name,
        public string $description,
        public bool $defaultEnabled,
    ) {}
}

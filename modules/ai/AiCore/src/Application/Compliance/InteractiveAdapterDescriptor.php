<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Enums\InteractiveResidency;

final readonly class InteractiveAdapterDescriptor
{
    /**
     * @param  list<string>  $kinds
     */
    public function __construct(
        public string $name,
        public InteractiveResidency $residency,
        public array $kinds,
    ) {}
}

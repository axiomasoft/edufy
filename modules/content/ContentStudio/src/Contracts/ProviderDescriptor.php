<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class ProviderDescriptor
{
    /**
     * @param  list<string>  $processingCountries
     * @param  list<string>  $capabilities
     */
    public function __construct(
        public string $adapterName,
        public ?ProviderResidency $residency,
        public array $processingCountries,
        public bool $supportsVoiceCloning,
        public array $capabilities,
        public ?bool $performsIdentification = null,
    ) {}
}

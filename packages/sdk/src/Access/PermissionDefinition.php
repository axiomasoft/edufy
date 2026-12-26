<?php

declare(strict_types=1);

namespace Edufy\Sdk\Access;

final readonly class PermissionDefinition
{
    /**
     * @param  list<string>  $supportedScopes
     * @param  list<string>  $flsFields
     * @param  list<string>  $legacyAliases
     */
    public function __construct(
        public string $key,
        public string $domain,
        public string $ownerModule,
        public string $title,
        public string $description = '',
        public string $riskClass = 'standard',
        public bool $sensitive = false,
        public array $supportedScopes = ['scope'],
        public array $flsFields = [],
        public array $legacyAliases = [],
    ) {}
}

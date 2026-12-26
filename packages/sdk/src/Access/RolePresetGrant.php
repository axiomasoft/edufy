<?php

declare(strict_types=1);

namespace Edufy\Sdk\Access;

final readonly class RolePresetGrant
{
    /** @param list<string> $permissionKeys */
    public function __construct(
        public string $presetKey,
        public string $roleCode,
        public array $permissionKeys,
    ) {}
}

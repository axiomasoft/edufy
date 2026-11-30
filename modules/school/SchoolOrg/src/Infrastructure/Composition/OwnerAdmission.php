<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Composition;

use Edufy\Runtime\ServiceCatalog;

final class OwnerAdmission
{
    public static function require(string $capability): void
    {
        ServiceCatalog::requireCapability($capability, 'school');
    }
}

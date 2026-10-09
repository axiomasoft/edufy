<?php

declare(strict_types=1);

namespace Edufy\Runtime;

/** Injectable view of the application's capability catalog (see ServiceCatalog::requireCapability). */
final class Capabilities
{
    public function requireCapability(string $id, ?string $owner = null): void
    {
        ServiceCatalog::requireCapability($id, $owner);
    }
}

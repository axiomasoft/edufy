<?php

declare(strict_types=1);

namespace Edufy\Sdk\Entity;

interface EntityTypeContributor
{
    /** @return list<EntityTypeDescriptor> */
    public function entityTypes(): array;
}

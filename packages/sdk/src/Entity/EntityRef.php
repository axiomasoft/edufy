<?php

declare(strict_types=1);

namespace Edufy\Sdk\Entity;

final readonly class EntityRef
{
    public function __construct(
        public EntityTypeKey $type,
        public string $id,
    ) {}
}

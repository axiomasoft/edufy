<?php

declare(strict_types=1);

namespace Edufy\Sdk\Entity;

final readonly class EntityTypeDescriptor
{
    public function __construct(
        public EntityTypeKey $key,
        public string $ownerModule,
        public string $title,
        public bool $supportsAttachments = false,
        public bool $supportsAudit = true,
    ) {}
}

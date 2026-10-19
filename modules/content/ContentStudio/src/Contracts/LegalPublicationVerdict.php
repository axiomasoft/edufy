<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

final readonly class LegalPublicationVerdict
{
    public function __construct(
        public bool $cleared,
        public ?string $reason = null,
    ) {}

    public static function cleared(): self
    {
        return new self(cleared: true);
    }

    public static function blocked(string $reason): self
    {
        return new self(cleared: false, reason: $reason);
    }
}

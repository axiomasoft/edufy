<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use LogicException;
use SensitiveParameter;

/** Owned by one controller invocation, captured directly by its kernel closures, never container state. */
final class ReviewerActorContext
{
    public function __construct(#[SensitiveParameter] private ?string $government, #[SensitiveParameter] private ?string $files) {}

    public function government(): ?string
    {
        return $this->government;
    }

    public function files(): ?string
    {
        return $this->files;
    }

    public function clear(): void
    {
        $this->government = $this->files = null;
    }

    public function __serialize(): array
    {
        throw new LogicException('Reviewer context cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('Reviewer context cannot be restored.');
    }

    public function __debugInfo(): array
    {
        return ['credentials' => '[redacted]'];
    }
}

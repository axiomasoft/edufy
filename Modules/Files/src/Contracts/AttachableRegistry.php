<?php

declare(strict_types=1);

namespace Files\Contracts;

interface AttachableRegistry
{
    public function register(string $attachableType, AttachableVisibility $visibility): void;

    public function has(string $attachableType): bool;

    public function visibilityFor(string $attachableType): AttachableVisibility;
}

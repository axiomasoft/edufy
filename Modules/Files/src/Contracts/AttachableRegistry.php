<?php

declare(strict_types=1);

namespace Files\Contracts;

use Closure;

interface AttachableRegistry
{
    /** @param AttachableVisibility|Closure(): AttachableVisibility $visibility */
    public function register(string $attachableType, AttachableVisibility|Closure $visibility): void;

    public function has(string $attachableType): bool;

    public function visibilityFor(string $attachableType): AttachableVisibility;
}

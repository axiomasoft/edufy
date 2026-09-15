<?php

declare(strict_types=1);

namespace Files\Infrastructure\Registry;

use Closure;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachableVisibility;
use LogicException;

final class AttachableRegistryImpl implements AttachableRegistry
{
    /** @var array<string, AttachableVisibility|Closure(): AttachableVisibility> */
    private array $entries = [];

    /** @param AttachableVisibility|Closure(): AttachableVisibility $visibility */
    public function register(string $attachableType, AttachableVisibility|Closure $visibility): void
    {
        if ($attachableType === '') {
            throw new LogicException('Тип носителя файла не может быть пустым.');
        }

        if (isset($this->entries[$attachableType])) {
            throw new LogicException("Тип носителя {$attachableType} уже зарегистрирован.");
        }

        $this->entries[$attachableType] = $visibility;
    }

    public function has(string $attachableType): bool
    {
        return isset($this->entries[$attachableType]);
    }

    public function visibilityFor(string $attachableType): AttachableVisibility
    {
        $visibility = $this->entries[$attachableType] ?? throw new LogicException("Незарегистрированный тип носителя {$attachableType}.");

        return $visibility instanceof Closure ? $visibility() : $visibility;
    }
}

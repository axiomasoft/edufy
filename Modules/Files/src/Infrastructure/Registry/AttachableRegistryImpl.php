<?php

declare(strict_types=1);

namespace Files\Infrastructure\Registry;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachableVisibility;
use LogicException;

final class AttachableRegistryImpl implements AttachableRegistry
{
    /** @var array<string, AttachableVisibility> */
    private array $entries = [];

    public function register(string $attachableType, AttachableVisibility $visibility): void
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
        return $this->entries[$attachableType] ?? throw new LogicException("Незарегистрированный тип носителя {$attachableType}.");
    }
}

<?php

declare(strict_types=1);

namespace Files\Infrastructure\Registry;

use Closure;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachableVisibility;
use Files\Contracts\AttachmentArchivePolicy;
use LogicException;

final class AttachableRegistryImpl implements AttachableRegistry
{
    /** @var array<string, array{visibility: AttachableVisibility|Closure(): AttachableVisibility, archive_policy: AttachmentArchivePolicy|null}> */
    private array $entries = [];

    /** @param AttachableVisibility|Closure(): AttachableVisibility $visibility */
    public function register(string $attachableType, AttachableVisibility|Closure $visibility, ?AttachmentArchivePolicy $archivePolicy = null): void
    {
        if ($attachableType === '') {
            throw new LogicException('Тип носителя файла не может быть пустым.');
        }

        if (isset($this->entries[$attachableType])) {
            throw new LogicException("Тип носителя {$attachableType} уже зарегистрирован.");
        }

        $this->entries[$attachableType] = ['visibility' => $visibility, 'archive_policy' => $archivePolicy];
    }

    public function has(string $attachableType): bool
    {
        return isset($this->entries[$attachableType]);
    }

    public function visibilityFor(string $attachableType): AttachableVisibility
    {
        $entry = $this->entries[$attachableType] ?? throw new LogicException("Незарегистрированный тип носителя {$attachableType}.");
        $visibility = $entry['visibility'];

        return $visibility instanceof Closure ? $visibility() : $visibility;
    }

    public function isArchived(string $attachableType, string $attachableId): bool
    {
        $entry = $this->entries[$attachableType] ?? throw new LogicException("Незарегистрированный тип носителя {$attachableType}.");

        return $entry['archive_policy']?->isArchived(attachableId: $attachableId) ?? false;
    }
}

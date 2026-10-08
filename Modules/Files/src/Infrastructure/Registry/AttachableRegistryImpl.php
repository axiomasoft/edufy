<?php

declare(strict_types=1);

namespace Files\Infrastructure\Registry;

use Closure;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachableVisibility;
use Files\Contracts\AttachmentArchivePolicy;
use Files\Contracts\NamedFileReference;
use Files\Infrastructure\Composition\AttachmentOwnerAdmission;
use LogicException;

final class AttachableRegistryImpl implements AttachableRegistry
{
    /** @var array<string, array{visibility: AttachableVisibility|Closure(): AttachableVisibility, archive_policy: AttachmentArchivePolicy|null, named_file_references: (Closure(): array<int, NamedFileReference>)|null}> */
    private array $entries = [];

    public function __construct(private readonly AttachmentOwnerAdmission $admission) {}

    /**
     * @param  AttachableVisibility|Closure(): AttachableVisibility  $visibility
     * @param  Closure(): array<int, NamedFileReference>|null  $namedFileReferences
     */
    public function register(string $attachableType, AttachableVisibility|Closure $visibility, ?AttachmentArchivePolicy $archivePolicy = null, ?Closure $namedFileReferences = null): void
    {
        $this->admission->assertType($attachableType);
        $this->admission->assertCallback($visibility);
        if ($archivePolicy !== null) {
            $this->admission->assertCallback($archivePolicy);
        }
        if ($namedFileReferences !== null) {
            $this->admission->assertCallback($namedFileReferences);
        }
        if ($attachableType === '') {
            throw new LogicException('Тип носителя файла не может быть пустым.');
        }

        if (isset($this->entries[$attachableType])) {
            throw new LogicException("Тип носителя {$attachableType} уже зарегистрирован.");
        }

        $this->entries[$attachableType] = [
            'visibility' => $visibility,
            'archive_policy' => $archivePolicy,
            'named_file_references' => $namedFileReferences,
        ];
    }

    public function has(string $attachableType): bool
    {
        $this->admission->assertType($attachableType);

        return isset($this->entries[$attachableType]);
    }

    public function visibilityFor(string $attachableType): AttachableVisibility
    {
        $this->admission->assertType($attachableType);

        $entry = $this->entries[$attachableType] ?? throw new LogicException("Незарегистрированный тип носителя {$attachableType}.");
        $visibility = $entry['visibility'];

        return $visibility instanceof Closure ? $visibility() : $visibility;
    }

    public function isArchived(string $attachableType, string $attachableId): bool
    {
        $this->admission->assertType($attachableType);

        $entry = $this->entries[$attachableType] ?? throw new LogicException("Незарегистрированный тип носителя {$attachableType}.");

        return $entry['archive_policy']?->isArchived(attachableId: $attachableId) ?? false;
    }

    public function namedFileReferences(): array
    {
        $references = [];

        foreach ($this->entries as $attachableType => $entry) {
            $resolver = $entry['named_file_references'];

            if ($resolver === null) {
                continue;
            }

            foreach ($resolver() as $reference) {
                if ($reference->attachableType !== $attachableType) {
                    throw new LogicException("Некорректная именованная ссылка для типа {$attachableType}.");
                }

                $references[] = $reference;
            }
        }

        return $references;
    }
}

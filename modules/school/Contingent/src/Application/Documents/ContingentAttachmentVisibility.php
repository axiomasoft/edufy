<?php

declare(strict_types=1);

namespace Contingent\Application\Documents;

use Contingent\Application\Ports\Files\AttachableVisibility;
use Contingent\Application\Ports\Files\FileData;
use Contingent\Application\Ports\Files\FileVisibility;
use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;

final readonly class ContingentAttachmentVisibility implements AttachableVisibility
{
    public function __construct(
        private SchoolPermissionReader $permissions,
        private ParentRelationshipReader $parents,
        private AccountReader $accounts,
    ) {}

    public function canView(FileData $file, string $actorId): bool
    {
        $type = $file->attachableType;
        $id = $file->attachableId;
        if ($type === null || $id === null || ! $this->accounts->exists($actorId)) {
            return false;
        }
        $document = match ($type) {
            EnrollmentOrder::class => EnrollmentOrder::query()->find($id),
            EducationDocument::class => EducationDocument::query()->find($id),
            default => null,
        };
        if ($document === null || $document->getAttribute('school_id') !== $file->schoolId) {
            return false;
        }
        if ($file->visibility === FileVisibility::Private && $file->uploadedBy !== $actorId) {
            return false;
        }
        if ($this->permissions->roleFor(actorId: $actorId, permission: 'app.contingent.documents.read') !== null) {
            return true;
        }

        return $document instanceof EducationDocument
            && ($document->student_id === $actorId || $this->parents->childrenAmong(parentId: $actorId, studentIds: [$document->student_id]) !== []);
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        // Raw orders and education documents have no public owner state. A media
        // consent cannot widen their audience (D58); public extracts need an owner contract.
        return false;
    }
}

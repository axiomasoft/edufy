<?php

declare(strict_types=1);

namespace Contingent\Application\Documents;

use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;
use Files\Contracts\AttachableVisibility;
use Files\Domain\Models\File;
use Identity\Contracts\AccountReader;
use Identity\Contracts\ParentRelationshipReader;
use Identity\Contracts\SchoolPermissionReader;

final readonly class ContingentAttachmentVisibility implements AttachableVisibility
{
    public function __construct(
        private SchoolPermissionReader $permissions,
        private ParentRelationshipReader $parents,
        private AccountReader $accounts,
    ) {}

    public function canView(File $file, string $actorId): bool
    {
        $type = $file->getAttribute('attachable_type');
        $id = $file->getAttribute('attachable_id');
        if (! is_string($type) || ! is_string($id) || ! $this->accounts->exists($actorId)) {
            return false;
        }
        $document = match ($type) {
            EnrollmentOrder::class => EnrollmentOrder::query()->find($id),
            EducationDocument::class => EducationDocument::query()->find($id),
            default => null,
        };
        if ($document === null || $document->getAttribute('school_id') !== $file->getAttribute('school_id')) {
            return false;
        }
        if ($file->getRawOriginal('visibility') === 'private' && $file->getAttribute('uploaded_by') !== $actorId) {
            return false;
        }
        if ($this->permissions->roleFor(actorId: $actorId, permission: 'app.contingent.documents.read') !== null) {
            return true;
        }

        return $document instanceof EducationDocument
            && ($document->student_id === $actorId || $this->parents->childrenAmong(parentId: $actorId, studentIds: [$document->student_id]) !== []);
    }

    public function canPublish(File $file, string $actorId): bool
    {
        // Raw orders and education documents have no public owner state. A media
        // consent cannot widen their audience (D58); public extracts need an owner contract.
        return false;
    }
}

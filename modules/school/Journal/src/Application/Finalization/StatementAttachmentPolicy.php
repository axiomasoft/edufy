<?php

declare(strict_types=1);

namespace Journal\Application\Finalization;

use Carbon\CarbonImmutable;
use Journal\Application\Ports\Files\AttachableVisibility;
use Journal\Application\Ports\Files\AttachmentArchivePolicy;
use Journal\Application\Ports\Files\FileData;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Infrastructure\Lifecycle\StatementRetentionPolicy;

final readonly class StatementAttachmentPolicy implements AttachableVisibility, AttachmentArchivePolicy
{
    public function __construct(private StatementRetentionPolicy $retention) {}

    public function isArchived(string $attachableId): bool
    {
        $statement = FinalizedStatement::query()->whereKey($attachableId)->lockForUpdate()->firstOrFail();

        $until = $this->retention->retainUntil(statement: $statement);

        return $until === null || $until->greaterThanOrEqualTo(CarbonImmutable::now());
    }

    public function canView(FileData $file, string $actorId): bool
    {
        return FinalizedStatement::query()->find($file->attachableId)?->finalized_by === $actorId;
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return false;
    }
}

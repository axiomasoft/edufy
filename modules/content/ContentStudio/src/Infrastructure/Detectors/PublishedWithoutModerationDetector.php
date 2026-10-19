<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Invariant 61 — published kb_entries without moderation metadata. */
final readonly class PublishedWithoutModerationDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        OwnerAdmission::require('content.infrastructure.detectors.publishedwithoutmoderationdetector.entryIds');
        $ids = DB::table('kb_entries')
            ->where('status', KbEntryStatus::Published->value)
            ->where(function (Builder $query): void {
                $query->whereNull('moderated_by')->orWhereNull('moderated_at');
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $strings = [];
        foreach ($ids as $id) {
            if (! is_string($id)) {
                throw new LogicException('Published KB entry ID must be a string.');
            }
            $strings[] = $id;
        }

        return $strings;
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use Illuminate\Support\Facades\DB;

/** Invariant 61 — published kb_entries without moderation metadata. */
final readonly class PublishedWithoutModerationDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        return DB::table('kb_entries')
            ->where('status', KbEntryStatus::Published->value)
            ->where(function ($query): void {
                $query->whereNull('moderated_by')->orWhereNull('moderated_at');
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }
}

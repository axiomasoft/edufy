<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;

/** Invariant 59 — published entries tied to protected sources without legal approval. */
final readonly class PublishedWithoutLegalApprovalDetector
{
    /** @return list<string> */
    public function entryIds(): array
    {
        $ids = [];
        OwnerAdmission::require('content.infrastructure.detectors.publishedwithoutlegalapprovaldetector.entryIds');
        foreach (DB::table('kb_entries as e')
            ->join('kb_sources as s', 's.id', '=', 'e.source_id')
            ->where('e.status', KbEntryStatus::Published->value)
            ->whereIn('s.source_type', ['soviet_textbook', 'modern_textbook', 'hybrid'])
            ->where('s.legal_status', '<>', KbLegalStatus::Approved->value)
            ->orderBy('e.id')
            ->pluck('e.id')
            ->all() as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}

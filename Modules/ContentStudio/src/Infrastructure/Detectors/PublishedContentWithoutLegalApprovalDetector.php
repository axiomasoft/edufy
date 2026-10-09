<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

/** Invariant 67 — published modules inherit kb legal gate. */
final readonly class PublishedContentWithoutLegalApprovalDetector
{
    /** @return list<string> */
    public function moduleIds(): array
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.detectors.publishedcontentwithoutlegalapprovaldetector.moduleIds');
        $ids = ModelSnapshot::stringList(DB::table('cnt_modules as m')
            ->join('cnt_courses as c', 'c.id', '=', 'm.course_id')
            ->join('kb_entries as e', 'e.id', '=', 'c.kb_entry_id')
            ->leftJoin('kb_sources as s', 's.id', '=', 'e.source_id')
            ->where('m.status', ContentModuleStatus::Published->value)
            ->whereIn('s.source_type', ['soviet_textbook', 'modern_textbook', 'hybrid'])
            ->where('s.legal_status', '<>', KbLegalStatus::Approved->value)
            ->orderBy('m.id')
            ->pluck('m.id')
            ->all());

        return $ids;
    }
}

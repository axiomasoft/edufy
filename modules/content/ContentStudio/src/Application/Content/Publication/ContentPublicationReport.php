<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final readonly class ContentPublicationReport
{
    public function violatingPublishedModuleCount(): int
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.publication.contentpublicationreport.violatingPublishedModuleCount', 'content');

        return (int) DB::table('cnt_modules as m')
            ->leftJoin('cnt_qa_reviews as r', 'r.module_id', '=', 'm.id')
            ->join('cnt_courses as c', 'c.id', '=', 'm.course_id')
            ->join('kb_entries as e', 'e.id', '=', 'c.kb_entry_id')
            ->leftJoin('kb_sources as s', 's.id', '=', 'e.source_id')
            ->where('m.status', ContentModuleStatus::Published->value)
            ->where(function (QueryBuilder $query): void {
                $query->where(function (QueryBuilder $verdict): void {
                    $verdict->whereNull('r.verdict')
                        ->orWhere('r.verdict', '<>', QaReviewVerdict::Approved->value);
                })
                    ->orWhereNull('m.age_rating')
                    ->orWhereNull('m.production_manifest')
                    ->orWhere(function (QueryBuilder $inner): void {
                        $inner->whereIn('s.source_type', ['soviet_textbook', 'modern_textbook', 'hybrid'])
                            ->where('s.legal_status', '<>', KbLegalStatus::Approved->value);
                    });
            })
            ->count();
    }
}

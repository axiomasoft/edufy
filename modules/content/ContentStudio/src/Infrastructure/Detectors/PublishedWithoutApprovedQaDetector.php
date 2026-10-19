<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Invariant 64 — published modules require approved QA review. */
final readonly class PublishedWithoutApprovedQaDetector
{
    /** @return list<string> */
    public function moduleIds(): array
    {
        OwnerAdmission::require('content.infrastructure.detectors.publishedwithoutapprovedqadetector.moduleIds');
        $ids = DB::table('cnt_modules as m')
            ->leftJoin('cnt_qa_reviews as r', 'r.module_id', '=', 'm.id')
            ->where('m.status', ContentModuleStatus::Published->value)
            ->where(function (Builder $query): void {
                $query->whereNull('r.id')
                    ->orWhere('r.verdict', '<>', QaReviewVerdict::Approved->value);
            })
            ->orderBy('m.id')
            ->pluck('m.id')
            ->all();

        return $this->stringIds($ids);
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private function stringIds(array $ids): array
    {
        $strings = [];
        foreach ($ids as $id) {
            if (! is_string($id)) {
                throw new LogicException('Published module ID must be a string.');
            }
            $strings[] = $id;
        }

        return $strings;
    }
}

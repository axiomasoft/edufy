<?php

declare(strict_types=1);

namespace Social\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Social\Infrastructure\Composition\OwnerAdmission;

final readonly class PromotedWithoutPendingDetector
{
    /** @return list<string> */
    public function postMetaIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.promotedwithoutpendingdetector.postMetaIds');

        return ModelSnapshot::stringList(
            DB::table('soc_post_meta as meta')
                ->whereNotNull('meta.source_post_ref')
                ->whereNotExists(function (Builder $query): void {
                    $query->selectRaw('1')->from('soc_post_promotions as promotion')
                        ->whereColumn('promotion.sockit_post_ref', 'meta.sockit_post_ref')
                        ->whereColumn('promotion.school_id', 'meta.school_id')
                        ->whereNotNull('promotion.confirmed_at');
                })
                ->orderBy('meta.id')->pluck('meta.id')->all(),
        );
    }
}

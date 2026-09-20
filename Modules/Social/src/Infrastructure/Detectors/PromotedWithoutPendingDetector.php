<?php

declare(strict_types=1);

namespace Social\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class PromotedWithoutPendingDetector
{
    /** @return list<string> */
    public function postMetaIds(): array
    {
        return ModelSnapshot::stringList(
            DB::table('soc_post_meta')->whereNotNull('source_post_ref')->orderBy('id')->pluck('id')->all(),
        );
    }
}

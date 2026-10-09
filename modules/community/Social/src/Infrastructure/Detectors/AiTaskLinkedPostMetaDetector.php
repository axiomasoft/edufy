<?php

declare(strict_types=1);

namespace Social\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;
use Social\Infrastructure\Composition\OwnerAdmission;

final readonly class AiTaskLinkedPostMetaDetector
{
    /** @return list<string> */
    public function postMetaIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.aitasklinkedpostmetadetector.postMetaIds');

        return ModelSnapshot::stringList(
            DB::table('soc_post_meta')->whereNotNull('ai_task_id')->orderBy('id')->pluck('id')->all(),
        );
    }
}

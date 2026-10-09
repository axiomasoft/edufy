<?php

declare(strict_types=1);

namespace Social\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class AiTaskLinkedPostMetaDetector
{
    /** @return list<string> */
    public function postMetaIds(): array
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.detectors.aitasklinkedpostmetadetector.postMetaIds');
        return ModelSnapshot::stringList(
            DB::table('soc_post_meta')->whereNotNull('ai_task_id')->orderBy('id')->pluck('id')->all(),
        );
    }
}

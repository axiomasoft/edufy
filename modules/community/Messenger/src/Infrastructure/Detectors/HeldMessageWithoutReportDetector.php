<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class HeldMessageWithoutReportDetector
{
    /** @return list<string> */
    public function heldMessageIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.heldmessagewithoutreportdetector.heldMessageIds');

        return ModelSnapshot::stringList(
            DB::table('msg_held_messages')->whereNull('report_id')->orderBy('id')->pluck('id')->all(),
        );
    }
}

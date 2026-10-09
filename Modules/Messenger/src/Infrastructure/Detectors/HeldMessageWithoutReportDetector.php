<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class HeldMessageWithoutReportDetector
{
    /** @return list<string> */
    public function heldMessageIds(): array
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.detectors.heldmessagewithoutreportdetector.heldMessageIds');
        return ModelSnapshot::stringList(
            DB::table('msg_held_messages')->whereNull('report_id')->orderBy('id')->pluck('id')->all(),
        );
    }
}

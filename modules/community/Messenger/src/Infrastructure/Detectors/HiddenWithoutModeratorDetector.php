<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class HiddenWithoutModeratorDetector
{
    /** @return list<string> */
    public function recordIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.hiddenwithoutmoderatordetector.recordIds');

        return ModelSnapshot::stringList(
            DB::table('msg_moderation_records')->where('status', 'hidden')->whereNull('hidden_by')->orderBy('id')->pluck('id')->all(),
        );
    }
}

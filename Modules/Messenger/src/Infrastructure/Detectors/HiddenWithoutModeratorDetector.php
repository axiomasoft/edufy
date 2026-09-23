<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class HiddenWithoutModeratorDetector
{
    /** @return list<string> */
    public function recordIds(): array
    {
        return ModelSnapshot::stringList(
            DB::table('msg_moderation_records')->where('status', 'hidden')->whereNull('hidden_by')->orderBy('id')->pluck('id')->all(),
        );
    }
}

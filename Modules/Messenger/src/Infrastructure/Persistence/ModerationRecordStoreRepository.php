<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Messenger\Domain\Enums\ModerationRecordStatus;
use Messenger\Domain\Enums\ModerationVerdict;
use Messenger\Domain\Models\ModerationRecord;

class ModerationRecordStoreRepository
{
    public function createForMessage(
        string $chatomMessageRef,
        ModerationVerdict $verdict,
        ?string $schoolId = null,
        ?string $aiTaskId = null,
        ?string $reportId = null,
    ): ModerationRecord {
        return ModerationRecord::query()->create([
            'chatom_message_ref' => $chatomMessageRef,
            'school_id' => $schoolId,
            'status' => ModerationRecordStatus::Flagged,
            'verdict' => $verdict,
            'ai_task_id' => $aiTaskId,
            'report_id' => $reportId,
        ]);
    }
}

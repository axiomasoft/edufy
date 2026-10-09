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
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.moderationrecordstorerepository.createForMessage');
        return ModerationRecord::query()->create([
            'chatom_message_ref' => $chatomMessageRef,
            'school_id' => $schoolId,
            'status' => ModerationRecordStatus::Flagged,
            'verdict' => $verdict,
            'ai_task_id' => $aiTaskId,
            'report_id' => $reportId,
        ]);
    }

    public function hideByModerator(
        string $chatomMessageRef,
        string $moderatorUserId,
        ?string $schoolId = null,
    ): ModerationRecord {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.moderationrecordstorerepository.hideByModerator');
        $record = ModerationRecord::query()
            ->where(column: 'chatom_message_ref', operator: '=', value: $chatomMessageRef)
            ->first();

        $attributes = [
            'status' => ModerationRecordStatus::Hidden,
            'hidden_by' => $moderatorUserId,
            'hidden_at' => now(),
        ];

        if ($record instanceof ModerationRecord) {
            $record->update($attributes);

            return $record->refresh();
        }

        return ModerationRecord::query()->create([
            'chatom_message_ref' => $chatomMessageRef,
            'school_id' => $schoolId,
            ...$attributes,
        ]);
    }

    /**
     * @param  list<string>  $chatomMessageRefs
     * @return array<string, ModerationRecord>
     */
    public function hiddenByMessageRefs(array $chatomMessageRefs): array
    {
        if ($chatomMessageRefs === []) {
            return [];
        }

        /** @var array<string, ModerationRecord> $hidden */
        $hidden = [];

        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.moderationrecordstorerepository.hiddenByMessageRefs');
        foreach (ModerationRecord::query()
            ->whereIn(column: 'chatom_message_ref', values: $chatomMessageRefs)
            ->where(column: 'status', operator: '=', value: ModerationRecordStatus::Hidden)
            ->get() as $record) {
            $hidden[$record->chatom_message_ref] = $record;
        }

        return $hidden;
    }
}

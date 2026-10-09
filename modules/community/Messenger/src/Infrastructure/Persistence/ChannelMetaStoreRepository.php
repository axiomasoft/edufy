<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Messenger\Contracts\ChannelKind;
use Messenger\Domain\Models\ChannelMeta;

final class ChannelMetaStoreRepository
{
    public function create(
        string $chatomChannelRef,
        ChannelKind $kind,
        ?string $schoolId = null,
        ?string $classId = null,
        ?string $classSubjectId = null,
        ?string $clubId = null,
        ?string $provisionedBy = null,
    ): ChannelMeta {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.channelmetastorerepository.create');
        return ChannelMeta::query()->create([
            'chatom_channel_ref' => $chatomChannelRef,
            'school_id' => $schoolId,
            'kind' => $kind,
            'class_id' => $classId,
            'class_subject_id' => $classSubjectId,
            'club_id' => $clubId,
            'provisioned_by' => $provisionedBy,
        ]);
    }

    public function findByChatomRef(string $chatomChannelRef): ?ChannelMeta
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.channelmetastorerepository.findByChatomRef');
        return ChannelMeta::query()
            ->where(column: 'chatom_channel_ref', operator: '=', value: $chatomChannelRef)
            ->first();
    }
}

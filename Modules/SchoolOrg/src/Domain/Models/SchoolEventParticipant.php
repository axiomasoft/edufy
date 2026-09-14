<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToRelatedSchool;
use SchoolOrg\Database\Factories\SchoolEventParticipantFactory;
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;

#[PersonalData(subject: 'user_id')]
#[Table(name: 'org_school_event_participants')]
final class SchoolEventParticipant extends Model
{
    /** @use HasFactory<SchoolEventParticipantFactory> */
    use BelongsToRelatedSchool, HasFactory, HasUuids;

    protected static function schoolRelation(): array
    {
        return ['event_id', SchoolEvent::class];
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return ['participant_role' => EventParticipantRole::class, 'status' => EventParticipantStatus::class, 'invited_at' => 'immutable_datetime', 'responded_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): SchoolEventParticipantFactory
    {
        return SchoolEventParticipantFactory::new();
    }
}

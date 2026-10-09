<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToRelatedSchool;
use Edufy\Kernel\Tenancy\RelatedSchoolRecord;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Database\Factories\SchoolEventParticipantFactory;
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;

/**
 * @property string $id
 * @property string $event_id
 * @property string $user_id
 * @property EventParticipantRole $participant_role
 * @property EventParticipantStatus $status
 * @property CarbonImmutable|null $invited_at
 * @property CarbonImmutable|null $responded_at
 */
#[PersonalData(subject: 'user_id')]
#[Table(name: 'org_school_event_participants')]
final class SchoolEventParticipant extends Model implements RelatedSchoolRecord
{
    /** @use HasFactory<SchoolEventParticipantFactory> */
    use BelongsToRelatedSchool, HasFactory, HasUuids;

    /** @return array{0: string, 1: class-string<SchoolEvent>} */
    public static function schoolRelation(): array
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

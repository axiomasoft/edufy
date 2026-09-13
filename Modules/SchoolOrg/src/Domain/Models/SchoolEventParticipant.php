<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Database\Factories\SchoolEventParticipantFactory;
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;

#[Table(name: 'org_school_event_participants')]
final class SchoolEventParticipant extends Model
{
    /** @use HasFactory<SchoolEventParticipantFactory> */
    use HasFactory, HasUuids;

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

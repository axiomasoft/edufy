<?php

declare(strict_types=1);

namespace Clubs\Domain\Models;

use Carbon\CarbonImmutable;
use Clubs\Database\Factories\ClubStaffVerificationFactory;
use Clubs\Domain\Enums\ClubStaffVerificationStatus;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $club_staff_id
 * @property string|null $school_id
 * @property ClubStaffVerificationStatus $status
 * @property array<array-key, mixed>|null $documents
 * @property string|null $request_id
 * @property string|null $case_id
 * @property string|null $review_notes
 * @property string|null $prescreen_content
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $reused_from_verification_id
 * @property string|null $reused_from_staff_verification_id
 * @property int $revision Persisted owner revision (D21): 1 at insert, advanced by the database on every change of the row or of its linked ClubStaff identity/school.
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[PersonalData(subject: 'club_staff_id')]
#[Table(name: 'org_club_staff_verifications')]
final class ClubStaffVerification extends Model
{
    /** @use HasFactory<ClubStaffVerificationFactory> */
    use BelongsToTenant, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return ['status' => ClubStaffVerificationStatus::class, 'documents' => 'array', 'resolved_at' => 'immutable_datetime', 'revision' => 'integer'];
    }

    protected static function newFactory(): ClubStaffVerificationFactory
    {
        return ClubStaffVerificationFactory::new();
    }

    /** @return BelongsTo<ClubStaff, $this> */
    public function clubStaff(): BelongsTo
    {
        return $this->belongsTo(related: ClubStaff::class, foreignKey: 'club_staff_id');
    }
}

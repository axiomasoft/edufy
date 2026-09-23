<?php

declare(strict_types=1);

namespace Showcase\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;
use Showcase\Database\Factories\EnrollmentRequestFactory;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\Concerns\HasEnrollmentRequestWritePath;

/**
 * @property string $id
 * @property string $site_id
 * @property string $school_id
 * @property string $parent_name
 * @property string $phone
 * @property string|null $email
 * @property int|null $child_grade
 * @property string|null $comment
 * @property EnrollmentRequestStatus $status
 * @property string|null $processed_by
 * @property string|null $enrollment_id
 * @property string|null $student_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_user_id')]
#[Table(name: 'pub_enrollment_requests')]
final class EnrollmentRequest extends Model
{
    /** @use HasFactory<EnrollmentRequestFactory> */
    use BelongsToSchool, HasEnrollmentRequestWritePath, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => EnrollmentRequestStatus::class,
        ];
    }

    protected static function newFactory(): EnrollmentRequestFactory
    {
        return EnrollmentRequestFactory::new();
    }
}

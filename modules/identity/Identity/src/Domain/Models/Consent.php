<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Identity\Database\Factories\ConsentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $parent_id
 * @property string $student_id
 * @property string|null $school_id
 * @property string $type
 * @property string|null $scope_type
 * @property string|null $scope_id
 * @property string $policy_version
 * @property bool $granted
 * @property CarbonImmutable $granted_at
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $evidence_hash
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_consents')]
final class Consent extends Model
{
    /** @use HasFactory<ConsentFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'granted' => 'boolean',
            'granted_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ConsentFactory
    {
        return ConsentFactory::new();
    }
}

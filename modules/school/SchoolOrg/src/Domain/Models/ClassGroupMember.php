<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use SchoolOrg\Database\Factories\ClassGroupMemberFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $group_id
 * @property string $student_id
 * @property Carbon $joined_at
 * @property Carbon|null $left_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'org_class_group_members')]
final class ClassGroupMember extends Model
{
    /** @use HasFactory<ClassGroupMemberFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['joined_at' => 'date', 'left_at' => 'date'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $member): void {
            $groupInSchool = ClassGroup::query()
                ->whereKey($member->group_id)
                ->where(column: 'school_id', operator: '=', value: $member->school_id)
                ->exists();

            if (! $groupInSchool) {
                throw new LogicException('Состав группы должен принадлежать школе группы.');
            }

            if ($member->left_at !== null && $member->left_at->lessThanOrEqualTo($member->joined_at)) {
                throw new LogicException('Окончание членства должно быть позднее начала.');
            }
        });
    }

    protected static function newFactory(): ClassGroupMemberFactory
    {
        return ClassGroupMemberFactory::new();
    }
}

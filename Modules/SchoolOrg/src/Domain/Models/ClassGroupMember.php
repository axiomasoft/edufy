<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\ClassGroupMemberFactory;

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

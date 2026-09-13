<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\ClassGroupMemberFactory;

#[Table(name: 'org_class_group_members')]
final class ClassGroupMember extends Model
{
    /** @use HasFactory<ClassGroupMemberFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saving(function (self $member): void {
            $groupInSchool = ClassGroup::query()
                ->whereKey($member->group_id)
                ->where(column: 'school_id', operator: '=', value: $member->school_id)
                ->exists();

            if (! $groupInSchool) {
                throw new LogicException('Состав группы должен принадлежать школе группы.');
            }
        });
    }

    protected static function newFactory(): ClassGroupMemberFactory
    {
        return ClassGroupMemberFactory::new();
    }
}

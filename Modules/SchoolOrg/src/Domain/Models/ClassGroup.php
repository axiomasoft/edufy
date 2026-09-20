<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\ClassGroupFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string|null $class_id
 * @property string $name
 * @property string|null $kind
 * @property bool $is_active
 */
#[Table(name: 'org_class_groups')]
final class ClassGroup extends Model
{
    /** @use HasFactory<ClassGroupFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $group): void {
            $yearInSchool = AcademicYear::query()
                ->whereKey($group->academic_year_id)
                ->where(column: 'school_id', operator: '=', value: $group->school_id)
                ->exists();

            if (! $yearInSchool) {
                throw new LogicException('Учебный год группы должен принадлежать её школе.');
            }

            if ($group->class_id === null) {
                return;
            }

            $classInSchool = SchoolClass::query()
                ->whereKey($group->class_id)
                ->where(column: 'school_id', operator: '=', value: $group->school_id)
                ->exists();

            if (! $classInSchool) {
                throw new LogicException('Класс группы должен принадлежать её школе.');
            }
        });
    }

    protected static function newFactory(): ClassGroupFactory
    {
        return ClassGroupFactory::new();
    }
}

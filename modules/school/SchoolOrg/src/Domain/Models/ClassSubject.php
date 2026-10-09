<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SchoolOrg\Database\Factories\ClassSubjectFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $class_id
 * @property string|null $group_id
 * @property string $discipline_id
 * @property string|null $teacher_id
 * @property string|null $scale_id
 * @property bool $ai_enabled
 */
#[PersonalData(subject: 'teacher_id')]
#[Table(name: 'idt_class_subjects')]
final class ClassSubject extends Model
{
    /** @use HasFactory<ClassSubjectFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ai_enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $subject): void {
            if (($subject->class_id === null) === ($subject->group_id === null)) {
                throw new LogicException('Преподавание адресуется ровно классу или группе.');
            }

            $recipient = $subject->class_id === null
                ? ClassGroup::query()->whereKey($subject->group_id)
                : SchoolClass::query()->whereKey($subject->class_id);

            if (! $recipient->where(column: 'school_id', operator: '=', value: $subject->school_id)->exists()) {
                throw new LogicException('Адресат преподавания должен принадлежать его школе.');
            }
        });
    }

    protected static function newFactory(): ClassSubjectFactory
    {
        return ClassSubjectFactory::new();
    }
}

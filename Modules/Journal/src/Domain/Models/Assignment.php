<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AssignmentFactory;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'lsn_assignments')]
final class Assignment extends Model
{
    /** @use HasFactory<AssignmentFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['topics' => 'array', 'due_at' => 'immutable_datetime', 'due_visible_to_parent' => 'boolean'];
    }

    protected static function newFactory(): AssignmentFactory
    {
        return AssignmentFactory::new();
    }
}

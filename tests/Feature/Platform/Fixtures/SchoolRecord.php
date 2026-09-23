<?php

namespace Tests\Feature\Platform\Fixtures;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

#[Table(name: 'fixture_school_records')]
final class SchoolRecord extends Model
{
    use BelongsToSchool, HasStateMachine, HasUuids;

    protected $guarded = [];
}

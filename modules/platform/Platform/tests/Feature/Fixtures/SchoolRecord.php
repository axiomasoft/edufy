<?php

namespace Platform\Tests\Feature\Fixtures;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Edufy\Kernel\StateMachine\HasStateMachine;

#[Table(name: 'fixture_school_records')]
final class SchoolRecord extends Model
{
    use BelongsToSchool, HasStateMachine, HasUuids;

    protected $guarded = [];
}

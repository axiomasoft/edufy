<?php

namespace Platform\Tests\Feature\Fixtures;

use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'fixture_school_records')]
final class SchoolRecord extends Model
{
    use BelongsToTenant, HasStateMachine, HasUuids;

    protected $guarded = [];
}

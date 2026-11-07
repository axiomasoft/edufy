<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_report_assignments')]
final class ReportAssignment extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['allowed_actions' => 'array', 'assignment_revision' => 'integer', 'revoked_at' => 'immutable_datetime'];
    }
}

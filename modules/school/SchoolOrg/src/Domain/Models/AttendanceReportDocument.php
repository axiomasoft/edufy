<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_attendance_reports')]
final class AttendanceReportDocument extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['current_revision' => 'integer', 'approved_revision' => 'integer', 'assignment_revision' => 'integer', 'hold_active' => 'boolean', 'erasure_restricted' => 'boolean', 'restricted_at' => 'immutable_datetime'];
    }
}

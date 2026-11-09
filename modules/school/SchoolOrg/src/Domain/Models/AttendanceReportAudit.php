<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_attendance_report_audits')]
final class AttendanceReportAudit extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'policy_snapshot' => 'array'];
    }
}

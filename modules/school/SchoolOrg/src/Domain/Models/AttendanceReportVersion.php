<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_attendance_report_versions')]
final class AttendanceReportVersion extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'document_payload' => 'array', 'policy_inputs' => 'array', 'editor_ids' => 'array', 'author_confirmation' => 'array', 'review_decision' => 'array', 'preview_binding' => 'array', 'school_approval' => 'array'];
    }
}

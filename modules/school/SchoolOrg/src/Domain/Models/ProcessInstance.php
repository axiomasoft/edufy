<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_process_instances')]
final class ProcessInstance extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['template_version' => 'integer', 'current_revision' => 'integer', 'approved_revision' => 'integer', 'audience_scope' => 'array', 'editor_ids' => 'array', 'assignment_revision' => 'integer', 'due_at' => 'immutable_datetime', 'source_bindings' => 'array', 'content_payload' => 'array', 'author_confirmation' => 'array', 'review_decision' => 'array', 'preview_binding' => 'array', 'approval_receipt' => 'array', 'hold_active' => 'boolean', 'withdrawn' => 'boolean'];
    }
}

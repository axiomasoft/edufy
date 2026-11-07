<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Table(name: 'org_process_versions')]
final class ProcessVersion extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'content_payload' => 'array', 'source_bindings' => 'array', 'editor_ids' => 'array', 'author_confirmation' => 'array', 'review_decision' => 'array', 'preview_binding' => 'array', 'approval_receipt' => 'array'];
    }
}

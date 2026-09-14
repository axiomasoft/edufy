<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\MarkDisputeFactory;
use Journal\Domain\Enums\MarkDisputeStatus;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

#[PersonalData(subject: 'raised_by')]
#[Table(name: 'jrn_mark_disputes')]
final class MarkDispute extends Model
{
    /** @use HasFactory<MarkDisputeFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['resolved_at' => 'immutable_datetime', 'status' => MarkDisputeStatus::class];
    }

    protected static function newFactory(): MarkDisputeFactory
    {
        return MarkDisputeFactory::new();
    }
}

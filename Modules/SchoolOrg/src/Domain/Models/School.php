<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Database\Factories\SchoolFactory;

#[Table(name: 'org_schools')]
final class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['settings' => 'array', 'is_active' => 'boolean', 'onboarded_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): SchoolFactory
    {
        return SchoolFactory::new();
    }
}

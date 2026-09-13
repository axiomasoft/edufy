<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\SchoolStaffFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'idt_school_staff')]
final class SchoolStaff extends Model
{
    /** @use HasFactory<SchoolStaffFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['hired_at' => 'date', 'fired_at' => 'date', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): SchoolStaffFactory
    {
        return SchoolStaffFactory::new();
    }
}

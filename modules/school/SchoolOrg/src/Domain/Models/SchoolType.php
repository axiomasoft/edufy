<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use SchoolOrg\Database\Factories\SchoolTypeFactory;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 */
#[Table(name: 'org_school_types')]
final class SchoolType extends Model
{
    /** @use HasFactory<SchoolTypeFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected static function newFactory(): SchoolTypeFactory
    {
        return SchoolTypeFactory::new();
    }
}

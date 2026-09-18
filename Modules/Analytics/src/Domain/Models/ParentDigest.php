<?php

declare(strict_types=1);

namespace Analytics\Domain\Models;

use Analytics\Database\Factories\ParentDigestFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

#[PersonalData(subject: 'parent_id')]
#[Table(name: 'jrn_parent_digest')]
final class ParentDigest extends Model
{
    /** @use HasFactory<ParentDigestFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    public const CREATED_AT = null;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'last_mark_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ParentDigestFactory
    {
        return ParentDigestFactory::new();
    }
}

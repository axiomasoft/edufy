<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\ConsentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_consents')]
final class Consent extends Model
{
    /** @use HasFactory<ConsentFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'granted_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): ConsentFactory
    {
        return ConsentFactory::new();
    }
}

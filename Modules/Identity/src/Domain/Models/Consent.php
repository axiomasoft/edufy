<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_consents')]
final class Consent extends Model
{
    use BelongsToSchool, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'granted' => 'boolean',
            'granted_at' => 'immutable_datetime',
        ];
    }
}

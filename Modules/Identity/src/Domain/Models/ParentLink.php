<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_parent_links')]
final class ParentLink extends Model
{
    use HasUuids;

    protected $guarded = [];
}

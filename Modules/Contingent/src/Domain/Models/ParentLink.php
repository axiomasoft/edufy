<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\ParentLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_parent_links')]
final class ParentLink extends Model
{
    /** @use HasFactory<ParentLinkFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['consent_given' => 'boolean', 'consent_at' => 'immutable_datetime'];
    }

    protected static function newFactory(): ParentLinkFactory
    {
        return ParentLinkFactory::new();
    }
}

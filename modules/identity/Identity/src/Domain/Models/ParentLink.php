<?php

declare(strict_types=1);

namespace Identity\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Identity\Database\Factories\ParentLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $parent_id
 * @property string $student_id
 * @property string $relation
 * @property bool $consent_given
 * @property CarbonImmutable|null $consent_at
 * @property string|null $consent_ip
 * @property bool $is_primary
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_parent_links')]
final class ParentLink extends Model
{
    /** @use HasFactory<ParentLinkFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'consent_given' => 'boolean',
            'consent_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ParentLinkFactory
    {
        return ParentLinkFactory::new();
    }
}

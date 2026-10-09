<?php

declare(strict_types=1);

namespace Social\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $author_user_id
 * @property string $source_post_ref
 * @property string|null $body
 * @property string|null $about_student_id
 * @property list<string>|null $depicted_student_ids
 * @property string|null $sockit_post_ref
 * @property string|null $confirmed_by
 * @property CarbonImmutable|null $confirmed_at
 */
#[PersonalData(subject: 'about_student_id')]
#[Table(name: 'soc_post_promotions')]
final class PostPromotion extends Model
{
    use BelongsToSchool, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['depicted_student_ids' => 'array', 'confirmed_at' => 'immutable_datetime'];
    }
}

<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\PromotionFactFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An executed edge, not a mutable promotion status.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $from_enrollment_id
 * @property string|null $to_enrollment_id
 * @property string $academic_year_id
 * @property int $source_grade
 * @property string $stage
 * @property string $edge
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_promotion_facts')]
final class PromotionFact extends Model
{
    /** @use HasFactory<PromotionFactFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['source_grade' => 'integer'];
    }

    protected static function newFactory(): PromotionFactFactory
    {
        return PromotionFactFactory::new();
    }
}

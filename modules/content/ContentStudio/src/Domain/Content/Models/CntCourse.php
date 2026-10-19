<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\CntCourseFactory;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant scope is inherited via {@see KbEntry} through kb_entry_id; cnt_ tables intentionally omit school_id.
 *
 * @property string $id
 * @property string $kb_entry_id
 * @property string|null $discipline_id
 * @property string $title
 * @property string $style_profile_id
 * @property string $status
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read KbEntry|null $kbEntry
 */
#[Table(name: 'cnt_courses')]
final class CntCourse extends Model
{
    /** @use HasFactory<CntCourseFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    /** @return BelongsTo<KbEntry, $this> */
    public function kbEntry(): BelongsTo
    {
        return $this->belongsTo(KbEntry::class, 'kb_entry_id');
    }

    protected static function newFactory(): CntCourseFactory
    {
        return CntCourseFactory::new();
    }
}

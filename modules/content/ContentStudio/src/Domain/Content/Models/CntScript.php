<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\CntScriptFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $module_id
 * @property string $template_id
 * @property int $version
 * @property string $visual_stream
 * @property string $audio_stream
 * @property string $status
 * @property string|null $approved_by
 * @property string|null $ai_task_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'attribution', via: 'content_attribution')]
#[Table(name: 'cnt_scripts')]
final class CntScript extends Model
{
    /** @use HasFactory<CntScriptFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    /** @return BelongsTo<CntModule, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(CntModule::class, 'module_id');
    }

    protected static function newFactory(): CntScriptFactory
    {
        return CntScriptFactory::new();
    }
}

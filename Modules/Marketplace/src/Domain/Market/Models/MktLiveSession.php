<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marketplace\Database\Factories\MktLiveSessionFactory;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Edufy\Kernel\Lifecycle\PersonalData;

/**
 * Платформенный контур маркетплейса: колонки `school_id` нет по конструкции (инв. 97).
 * Модель намеренно вне глобального tenancy-скоупа `BelongsToSchool`.
 *
 * @property string $id
 * @property string $listing_id
 * @property string $author_profile_id
 * @property string|null $title
 * @property CarbonImmutable $starts_at
 * @property string $timezone
 * @property int|null $duration_minutes
 * @property array<string, mixed>|null $external_meeting
 * @property string|null $recording_file_id
 * @property bool $recording_required
 * @property MktLiveSessionStatus $status
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'listing_id', via: 'mkt_live_session_students')]
#[Table(name: 'mkt_live_sessions')]
final class MktLiveSession extends Model
{
    /** @use HasFactory<MktLiveSessionFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MktLiveSessionStatus::class,
            'starts_at' => 'immutable_datetime',
            'external_meeting' => 'array',
            'recording_required' => 'boolean',
        ];
    }

    /** @return BelongsTo<MktListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(related: MktListing::class, foreignKey: 'listing_id');
    }

    /** @return BelongsTo<MktAuthorProfile, $this> */
    public function authorProfile(): BelongsTo
    {
        return $this->belongsTo(related: MktAuthorProfile::class, foreignKey: 'author_profile_id');
    }

    protected static function newFactory(): MktLiveSessionFactory
    {
        return MktLiveSessionFactory::new();
    }
}

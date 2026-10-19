<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marketplace\Domain\Market\Models\MktLiveSession;

/**
 * @property string $id
 * @property string $live_session_id
 * @property string $recording_file_id
 * @property CarbonImmutable $destroyed_at
 * @property string $basis
 * @property array<string, mixed>|null $evidence
 */
#[Table(name: 'mkt_recording_destructions')]
final class MktRecordingDestruction extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'destroyed_at' => 'immutable_datetime',
            'evidence' => 'array',
        ];
    }

    /** @return BelongsTo<MktLiveSession, $this> */
    public function liveSession(): BelongsTo
    {
        return $this->belongsTo(related: MktLiveSession::class, foreignKey: 'live_session_id');
    }
}

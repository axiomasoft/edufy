<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $author_profile_id
 * @property int $version
 * @property string $content_hash
 * @property string $body
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property CarbonImmutable|null $accepted_at
 * @property string|null $accepted_by
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'mkt_partner_agreements')]
final class MktPartnerAgreement extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_datetime',
            'effective_to' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MktAuthorProfile, $this> */
    public function authorProfile(): BelongsTo
    {
        return $this->belongsTo(related: MktAuthorProfile::class, foreignKey: 'author_profile_id');
    }
}

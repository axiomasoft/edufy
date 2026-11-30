<?php

declare(strict_types=1);

namespace Marketplace\Domain\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class AiCreditPack extends Model
{
    use HasUuids;

    protected $table = 'mkt_ai_credit_packs';

    protected $fillable = [
        'sku', 'title', 'credits_minor', 'price_minor', 'tax_class', 'target_segment', 'expires_after_days', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'credits_minor' => 'integer',
            'price_minor' => 'integer',
            'expires_after_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}

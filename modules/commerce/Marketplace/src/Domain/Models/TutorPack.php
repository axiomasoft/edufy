<?php

declare(strict_types=1);

namespace Marketplace\Domain\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class TutorPack extends Model
{
    use HasUuids;

    protected $table = 'mkt_tutor_packs';

    protected $fillable = [
        'sku', 'title', 'tutor_profile_id', 'seconds_total', 'price_minor', 'step_quantity', 'tax_class', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'seconds_total' => 'integer',
            'price_minor' => 'integer',
            'step_quantity' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}

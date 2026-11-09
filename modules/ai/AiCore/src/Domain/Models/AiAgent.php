<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Database\Factories\AiAgentFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property AgentAutonomy $autonomy
 * @property bool $default_enabled
 * @property string $credit_price
 * @property array<string, mixed>|null $config
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'ai_agents')]
final class AiAgent extends Model
{
    /** @use HasFactory<AiAgentFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'autonomy' => AgentAutonomy::class,
            'default_enabled' => 'boolean',
            'credit_price' => 'decimal:4',
            'config' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): AiAgentFactory
    {
        return AiAgentFactory::new();
    }
}

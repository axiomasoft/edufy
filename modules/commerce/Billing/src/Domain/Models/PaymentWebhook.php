<?php

declare(strict_types=1);

namespace Billing\Domain\Models;

use Billing\Database\Factories\PaymentWebhookFactory;
use Billing\Domain\Enums\WebhookStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $provider
 * @property string $external_event_id
 * @property array<string, mixed> $payload
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 * @property WebhookStatus $status
 * @property int $attempt_count
 * @property CarbonImmutable|null $next_retry_at
 * @property string|null $last_error
 */
#[Table(name: 'bil_payment_webhooks')]
final class PaymentWebhook extends Model
{
    /** @use HasFactory<PaymentWebhookFactory> */
    use HasFactory, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'status' => WebhookStatus::class,
            'payload' => 'array',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'next_retry_at' => 'immutable_datetime',
            'attempt_count' => 'integer',
        ];
    }

    protected static function newFactory(): PaymentWebhookFactory
    {
        return PaymentWebhookFactory::new();
    }
}

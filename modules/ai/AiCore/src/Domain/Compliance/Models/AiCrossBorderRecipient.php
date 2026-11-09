<?php

declare(strict_types=1);

namespace AiCore\Domain\Compliance\Models;

use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Документированная оценка иностранного получателя. Данные контрагента, не субъекта.
 *
 * @property string $id
 * @property string $provider_adapter
 * @property string $recipient_name
 * @property string $recipient_address
 * @property array<string, mixed> $recipient_contacts
 * @property list<string> $processing_countries
 * @property AdequacyStatus $adequacy_status
 * @property CarbonImmutable $assessment_date
 * @property string $protection_measures
 * @property string $termination_conditions
 * @property string|null $dpa_reference
 * @property CarbonImmutable|null $dpa_signed_at
 * @property bool $prohibits_model_training
 * @property string $recorded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'ai_cross_border_recipients')]
final class AiCrossBorderRecipient extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'recipient_contacts' => 'array',
            'processing_countries' => 'array',
            'adequacy_status' => AdequacyStatus::class,
            'assessment_date' => 'immutable_date',
            'dpa_signed_at' => 'immutable_date',
            'prohibits_model_training' => 'boolean',
        ];
    }
}

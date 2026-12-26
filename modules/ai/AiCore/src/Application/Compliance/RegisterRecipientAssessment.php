<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use DateTimeImmutable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class RegisterRecipientAssessment
{
    /**
     * @param  array<string, mixed>  $recipientContacts
     * @param  list<string>  $processingCountries
     */
    public function execute(
        string $authorId,
        string $providerAdapter,
        string $recipientName,
        string $recipientAddress,
        array $recipientContacts,
        array $processingCountries,
        AdequacyStatus $adequacyStatus,
        DateTimeImmutable $assessmentDate,
        string $protectionMeasures,
        string $terminationConditions,
        ?string $dpaReference,
        ?DateTimeImmutable $dpaSignedAt,
        bool $prohibitsModelTraining,
    ): AiCrossBorderRecipient {
        $this->requireText(value: $authorId, field: 'recorded_by');
        $this->requireText(value: $providerAdapter, field: 'provider_adapter');
        $this->requireText(value: $recipientName, field: 'recipient_name');
        $this->requireText(value: $recipientAddress, field: 'recipient_address');
        $this->requireText(value: $protectionMeasures, field: 'protection_measures');
        $this->requireText(value: $terminationConditions, field: 'termination_conditions');

        if ($recipientContacts === [] || $processingCountries === []) {
            throw new InvalidArgumentException('Оценка получателя требует контакты и страны обработки.');
        }

        RuntimeOwnerAdmission::requireFor('ai.application.compliance.registerrecipientassessment.execute', 'ai');

        return DB::transaction(function () use (
            $authorId,
            $providerAdapter,
            $recipientName,
            $recipientAddress,
            $recipientContacts,
            $processingCountries,
            $adequacyStatus,
            $assessmentDate,
            $protectionMeasures,
            $terminationConditions,
            $dpaReference,
            $dpaSignedAt,
            $prohibitsModelTraining,
        ): AiCrossBorderRecipient {
            return AiCrossBorderRecipient::query()->create([
                'provider_adapter' => $providerAdapter,
                'recipient_name' => $recipientName,
                'recipient_address' => $recipientAddress,
                'recipient_contacts' => $recipientContacts,
                'processing_countries' => $processingCountries,
                'adequacy_status' => $adequacyStatus,
                'assessment_date' => $assessmentDate->format('Y-m-d'),
                'protection_measures' => $protectionMeasures,
                'termination_conditions' => $terminationConditions,
                'dpa_reference' => $dpaReference,
                'dpa_signed_at' => $dpaSignedAt?->format('Y-m-d'),
                'prohibits_model_training' => $prohibitsModelTraining,
                'recorded_by' => $authorId,
            ]);
        });
    }

    private function requireText(string $value, string $field): void
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("Поле {$field} не заполняется значением по умолчанию.");
        }
    }
}

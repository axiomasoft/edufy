<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class CrossBorderReport
{
    /** @return list<array<string, mixed>> */
    public function execute(): array
    {
        $rows = [];

        RuntimeOwnerAdmission::requireFor('ai.application.compliance.crossborderreport.execute', 'ai');
        foreach (AiCrossBorderRecipient::query()->orderBy(column: 'assessment_date')->orderBy(column: 'id')->get() as $recipient) {
            $notifications = [];
            foreach (AiCrossBorderNotification::query()->where(column: 'recipient_id', operator: '=', value: $recipient->id)->orderBy(column: 'submitted_at')->get() as $notification) {
                $notifications[] = [
                    'purpose' => $notification->purpose,
                    'legal_basis' => $notification->legal_basis,
                    'subject_categories' => $notification->subject_categories,
                    'data_categories' => $notification->data_categories,
                    'submitted_at' => $notification->submitted_at->toDateString(),
                    'review_deadline' => $notification->review_deadline->toDateString(),
                    'verdict' => $notification->verdict->value,
                    'verdict_at' => $notification->verdict_at?->toDateString(),
                ];
            }

            $rows[] = [
                'provider_adapter' => $recipient->provider_adapter,
                'recipient_name' => $recipient->recipient_name,
                'recipient_address' => $recipient->recipient_address,
                'recipient_contacts' => $recipient->recipient_contacts,
                'processing_countries' => $recipient->processing_countries,
                'adequacy_status' => $recipient->adequacy_status->value,
                'assessment_date' => $recipient->assessment_date->toDateString(),
                'protection_measures' => $recipient->protection_measures,
                'termination_conditions' => $recipient->termination_conditions,
                'dpa_reference' => $recipient->dpa_reference,
                'dpa_signed_at' => $recipient->dpa_signed_at?->toDateString(),
                'prohibits_model_training' => $recipient->prohibits_model_training,
                'notifications' => $notifications,
            ];
        }

        return $rows;
    }
}

<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use AiCore\Domain\Compliance\Enums\CrossBorderDenyReason;
use AiCore\Domain\Compliance\Enums\InteractiveResidency;
use AiCore\Domain\Compliance\Enums\RknVerdict;
use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use AiCore\Domain\Compliance\RussianProductionCalendar;
use DateTimeImmutable;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use LogicException;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;

/**
 * Иностранный интерактивный вызов проходит только при четырёх раздельных фактах
 * и втором рубильнике. Адекватность читается в момент вызова и не выводится из
 * участия страны в Конвенции СЕ. Пустая оценка не создаётся и не считается пройденной.
 */
final readonly class CrossBorderInteractiveGate
{
    public const string CONSENT_TYPE = 'cross_border_transfer';

    public const string SWITCH_KEY = 'ai.allow_cross_border_interactive';

    public function __construct(
        private InteractiveAdapterCatalog|false|null $adapters = null,
        private RussianProductionCalendar|false|null $calendar = null,
        private ConsentService|false|null $consents = null,
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function authorize(
        string $studentId,
        string $schoolId,
        string $adapterName,
        string $kind,
        DateTimeImmutable $asOf,
    ): CrossBorderDecision {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.compliance.crossborderinteractivegate.authorize');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);
        $adapter = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->adapters, \AiCore\Application\Compliance\InteractiveAdapterCatalog::class)->find(adapterName: $adapterName);

        if ($adapter === null || ! in_array($kind, $adapter->kinds, true)) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::UnknownResidency);
        }

        if ($adapter->residency === InteractiveResidency::Ru) {
            return CrossBorderDecision::allow();
        }

        $recipient = AiCrossBorderRecipient::query()
            ->where(column: 'provider_adapter', operator: '=', value: $adapterName)
            ->whereNotNull('assessment_date')
            ->orderByDesc(column: 'assessment_date')
            ->orderByDesc(column: 'id')
            ->first();

        if ($recipient === null) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::MissingRecipient);
        }

        $notification = AiCrossBorderNotification::query()
            ->where(column: 'recipient_id', operator: '=', value: $recipient->id)
            ->orderByDesc(column: 'submitted_at')
            ->orderByDesc(column: 'id')
            ->first();

        if ($notification === null) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::MissingNotification);
        }

        $strictCountry = in_array($recipient->adequacy_status, [AdequacyStatus::NonAdequate, AdequacyStatus::Unknown], true);

        if ($strictCountry) {
            try {
                $legalDeadline = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->calendar, \AiCore\Domain\Compliance\RussianProductionCalendar::class)->addWorkingDays(submittedAt: $notification->submitted_at, workingDays: 10);
            } catch (LogicException) {
                return CrossBorderDecision::deny(reason: CrossBorderDenyReason::CalendarUnavailable);
            }

            $stored = $notification->review_deadline->format('Y-m-d');
            $effective = max($legalDeadline->format('Y-m-d'), $stored);
            if ($asOf->format('Y-m-d') < $effective) {
                return CrossBorderDecision::deny(reason: CrossBorderDenyReason::ReviewWindowOpen);
            }
        }

        if (in_array($notification->verdict, [RknVerdict::Restricted, RknVerdict::Prohibited], true)) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::VerdictBlocksTransfer);
        }

        if ($recipient->dpa_reference === null || trim($recipient->dpa_reference) === '' || ! $recipient->prohibits_model_training) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::DpaDoesNotProhibitTraining);
        }

        if ($strictCountry && ! $this->representativeConsented(studentId: $studentId, schoolId: $schoolId)) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::MissingConsent);
        }

        $enabled = (bool) \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(
            key: self::SWITCH_KEY,
            scopeIds: ['school' => $schoolId],
        );

        if (! $enabled) {
            return CrossBorderDecision::deny(reason: CrossBorderDenyReason::SwitchOff);
        }

        return CrossBorderDecision::allow();
    }

    private function representativeConsented(string $studentId, string $schoolId): bool
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.compliance.crossborderinteractivegate.representativeConsented');
        $consent = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consents, \AiCore\Application\Ports\Identity\ConsentService::class)->current(
            studentId: $studentId,
            type: self::CONSENT_TYPE,
            scope: ConsentScope::School,
            schoolId: $schoolId,
        );

        return $consent !== null && $consent->granted && $consent->actorId !== $studentId;
    }
}

<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Usage;

use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Contracts\Data\Envelopes\UsageFactV2;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Usage\Contracts\SourceCompletenessIntake;
use Billium\Usage\Contracts\UsageAttribution;
use Billium\Usage\Data\AttributionSnapshot;
use Billium\Usage\Data\Commands\RecordSourceCompleteness;
use Billium\Usage\Data\FreezeReceipt;
use Billium\Usage\Enums\CompletenessStatus;
use Billium\Usage\Internal\Services\DatabaseSourceCompletenessIntake;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class EdufyUsageAttribution implements SourceCompletenessIntake, UsageAttribution
{
    public function __construct(
        private EdufyMerchantCredentials $authority,
        private CallerContext $callers,
        private DatabaseSourceCompletenessIntake $completeness,
    ) {}

    public function record(RecordSourceCompleteness $command): FreezeReceipt
    {
        $evidence = $command->evidence;
        if ($evidence->sourceRef === 'tariffler' && $evidence->status === CompletenessStatus::Complete) {
            $caller = $this->callers->current();
            $binding = [$caller->installationRef, $command->sellerRef, $command->environment, $evidence->evidenceDigest];
            $manifest = $this->authority->claims('window-manifest', $binding);
            if (! is_string($manifest['manifestDigest'] ?? null) || ! preg_match('/^sha256:[a-f0-9]{64}$/D', $manifest['manifestDigest'])
                || $manifest['manifestDigest'] !== $evidence->repairOrReplayRef) {
                throw new DomainException('tariffler_window_manifest_mismatch');
            }
        }

        return $this->completeness->record($command);
    }

    public function resolve(Caller $caller, UsageFactV2 $fact): ?AttributionSnapshot
    {
        if ($fact->sellerRef !== $caller->sellerRef || ! in_array($fact->source, $caller->sourceAuthorities, true)) {
            return null;
        }
        // The signed source dossier pins the exact normalized fact, manifest and commercial period.
        $window = $this->authority->claims('usage-window', [$caller->installationRef, $caller->sellerRef,
            $caller->environment, $fact->source, $fact->digest]);
        if (! is_string($window['manifestDigest'] ?? null) || ! preg_match('/^sha256:[a-f0-9]{64}$/D', $window['manifestDigest'])) {
            return null;
        }
        $base = DB::connection(config('billium.connection'))->table('commerce.bil_billing_profiles as p')
            ->join('commerce.bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where('p.id', $window['profileId'])->where('p.version', $window['profileVersion'])
            ->where('p.billium_account_ref', $fact->attribution->billingAccountRef)
            ->where('p.created_at', '<=', $fact->interval->start);
        $cols = ['p.id', 'p.version', 'p.billium_account_ref', 'p.contract_number', 'e.owner_type', 'e.owner_id'];
        $profile = (clone $base)->whereNull('p.archived_at')->first($cols)
            ?? (clone $base)->where('p.archived_at', '>=', $fact->interval->end)->first($cols);
        if ($profile === null || $profile->owner_type !== $window['segment']) {
            return null;
        }
        $attribution = (object) [
            'billingAccountRef' => $profile->billium_account_ref,
            'customerRef' => $profile->owner_id,
            'agreementRef' => $profile->contract_number ?? $window['subscriptionRef'],
            'agreementRevision' => $window['agreementRevision'],
            'componentRef' => $window['componentRef'],
            'subjectRef' => $window['subjectRef'],
            'effectiveAt' => $window['validFrom'],
            'attributionVersion' => 'host_snapshot/1',
        ];

        return new AttributionSnapshot($caller->sellerRef, $attribution, $profile->owner_type.':'.$profile->id.':'.$profile->version,
            $window['validFrom'], $window['validUntil'], $window['periodRef'], $window['periodStart'], $window['periodEnd']);
    }
}

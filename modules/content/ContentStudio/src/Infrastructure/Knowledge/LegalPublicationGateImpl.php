<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use Carbon\CarbonImmutable;
use ContentStudio\Application\Knowledge\Legal\KbSourceLegalPolicy;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Contracts\LegalPublicationVerdict;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbMaterialOriginal;
use ContentStudio\Domain\Knowledge\Models\KbMaterialRightsRevision;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class LegalPublicationGateImpl implements LegalPublicationGate
{
    public function __construct(private KbSourceLegalPolicy $policy) {}

    public function isCleared(string $kbEntryId): LegalPublicationVerdict
    {
        OwnerAdmission::require('content.infrastructure.knowledge.legalpublicationgateimpl.isCleared');
        $entry = KbEntry::query()->findOrFail($kbEntryId);

        if ($entry->source_id === null) {
            return LegalPublicationVerdict::cleared();
        }

        $source = $entry->relationLoaded('source')
            ? $entry->source
            : KbSource::query()->find($entry->source_id);

        if ($source === null) {
            return LegalPublicationVerdict::blocked(reason: 'kb_source_missing');
        }

        $hasMaterialLifecycle = KbMaterialOriginal::query()->where('source_id', $source->id)->exists()
            || KbMaterialRightsRevision::query()->where('source_id', $source->id)->exists();

        // The existing methodology exception covers unreviewed original synthesis, never a pending or rejected review.
        if (! $hasMaterialLifecycle
            && $source->source_type === KbSourceType::ExtractedMethodology
            && in_array($source->legal_status, [KbLegalStatus::Unreviewed, KbLegalStatus::Approved], true)) {
            return LegalPublicationVerdict::cleared();
        }

        if ($source->legal_status !== KbLegalStatus::Approved) {
            return LegalPublicationVerdict::blocked(reason: 'legal_status_not_approved');
        }

        if ($hasMaterialLifecycle) {
            $activeOriginal = KbMaterialOriginal::query()
                ->where('source_id', $source->id)
                ->where('source_revision', $source->source_revision)
                ->where('status', 'active')
                ->latest('version_number')
                ->first();

            if ($activeOriginal === null) {
                return LegalPublicationVerdict::blocked(reason: 'material_original_not_current');
            }

            $latestRights = KbMaterialRightsRevision::query()
                ->where('source_id', $source->id)
                ->orderByDesc('rights_revision')
                ->first();

            $now = CarbonImmutable::now('UTC');
            if ($latestRights === null || ! $latestRights->isCurrentAt($now, $source->source_revision, $activeOriginal->id)) {
                return LegalPublicationVerdict::blocked(reason: 'material_rights_not_current');
            }

            if (
                in_array('transformation.publication', $latestRights->denied_actions, true)
                || ! in_array('transformation.publication', $latestRights->allowed_actions, true)
            ) {
                return LegalPublicationVerdict::blocked(reason: 'material_rights_action_denied');
            }
        }

        if (! $this->policy->hasRightsBasis($source->getAttributes())) {
            return LegalPublicationVerdict::blocked(reason: 'legal_rights_basis_missing');
        }

        return LegalPublicationVerdict::cleared();
    }
}

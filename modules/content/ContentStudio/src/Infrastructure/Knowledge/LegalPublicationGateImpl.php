<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Knowledge;

use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Contracts\LegalPublicationVerdict;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class LegalPublicationGateImpl implements LegalPublicationGate
{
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

        if ($source->source_type === KbSourceType::ExtractedMethodology) {
            return LegalPublicationVerdict::cleared();
        }

        if (! in_array($source->source_type, [KbSourceType::SovietTextbook, KbSourceType::ModernTextbook, KbSourceType::Hybrid], true)) {
            return LegalPublicationVerdict::cleared();
        }

        if ($source->legal_status !== KbLegalStatus::Approved) {
            return LegalPublicationVerdict::blocked(reason: 'legal_status_not_approved');
        }

        return LegalPublicationVerdict::cleared();
    }
}

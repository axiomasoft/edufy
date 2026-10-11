<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class PublicationGuards
{
    public function __construct(
        private LegalPublicationGate|false|null $legalGate = null,
        private EntitlementPort|false|null $entitlements = null,
        private AuditPort|false|null $audit = null,
        private TenantContext|false|null $tenant = null,
        private ModulePublicationContext|false|null $context = null,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canPublish(array $snapshot, array $payload): bool
    {
        $report = OwnerAdmission::resolve($this->context, ModulePublicationContext::class)->report;
        $moduleId = $snapshot['id'] ?? null;
        if (! is_string($moduleId) || $moduleId === '') {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: module_id_missing';

            return false;
        }

        OwnerAdmission::require('content.application.content.publication.publicationguards.canPublish');
        $module = CntModule::query()
            ->with(['course.kbEntry.source'])
            ->whereKey($moduleId)
            ->first();

        if ($module === null) {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: module_missing';

            return false;
        }

        $kbEntry = $module->course?->kbEntry;
        if ($kbEntry === null) {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: kb_entry_missing';

            return false;
        }

        $kbEntryId = $kbEntry->getKey();
        if (! is_string($kbEntryId)) {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: kb_entry_id_invalid';

            return false;
        }
        $legal = OwnerAdmission::resolve($this->legalGate, LegalPublicationGate::class)->isCleared(kbEntryId: $kbEntryId);
        if (! $legal->cleared) {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: '.($legal->reason ?? 'legal_gate');

            return false;
        }
        $report->legalOutcome = 'cleared';

        if (! $this->hasApprovedQaReview(moduleId: $moduleId)) {
            $report->blockingGuard = 'qa';
            $report->qaOutcome = 'blocked: approved_review_missing';

            return false;
        }
        $report->qaOutcome = 'cleared';

        $ageRating = $snapshot['age_rating'] ?? null;
        $ageBasis = $snapshot['age_rating_basis'] ?? null;
        if ($ageRating === null || $ageRating === '' || ! is_string($ageBasis) || trim($ageBasis) === '') {
            $report->blockingGuard = 'age';
            $report->ageOutcome = 'blocked: age_rating_or_basis_missing';

            return false;
        }
        $report->ageOutcome = 'cleared';

        if (! $this->entitlementAllowsPublication(entry: $kbEntry, moduleId: $moduleId, report: $report)) {
            $report->blockingGuard = 'entitlement';

            return false;
        }

        return true;
    }

    private function hasApprovedQaReview(string $moduleId): bool
    {
        OwnerAdmission::require('content.application.content.publication.publicationguards.hasApprovedQaReview');

        return CntQaReview::query()
            ->where('module_id', $moduleId)
            ->where('verdict', QaReviewVerdict::Approved->value)
            ->exists();
    }

    private function entitlementAllowsPublication(KbEntry $entry, string $moduleId, PublicationReport $report): bool
    {
        OwnerAdmission::require('content.application.content.publication.publicationguards.entitlementAllowsPublication');
        $schoolId = $this->resolveHolderSchoolId(entry: $entry);
        if ($schoolId === null) {
            $line = 'инв. 45 — n/a (platform-scope, держателя нет)';
            $report->entitlementOutcome = $line;
            OwnerAdmission::resolve($this->audit, AuditPort::class)->write(new AuditRecord(
                action: 'content.module.publication.entitlement_na',
                schoolId: OwnerAdmission::resolve($this->tenant, TenantContext::class)->key()->storedId(),
                objectType: 'cnt_module',
                objectId: $moduleId,
                payload: ['line' => $line],
            ));

            return true;
        }

        if (OwnerAdmission::resolve($this->entitlements, EntitlementPort::class)->creditGrant(schoolId: $schoolId) === null) {
            $report->entitlementOutcome = 'blocked: entitlement_missing_for_holder';

            return false;
        }

        $report->entitlementOutcome = 'cleared';

        return true;
    }

    private function resolveHolderSchoolId(KbEntry $entry): ?string
    {
        if ($entry->scope_type === 'org_schools' && is_string($entry->scope_id) && $entry->scope_id !== '') {
            return $entry->scope_id;
        }

        return null;
    }
}

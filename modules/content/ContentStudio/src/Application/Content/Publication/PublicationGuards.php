<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use Billing\Contracts\EntitlementPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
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
        $report = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->context, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->report;
        $moduleId = $snapshot['id'] ?? null;
        if (! is_string($moduleId) || $moduleId === '') {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: module_id_missing';

            return false;
        }

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.publication.publicationguards.canPublish');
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
        $legal = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->legalGate, \ContentStudio\Contracts\LegalPublicationGate::class)->isCleared(kbEntryId: $kbEntryId);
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
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.publication.publicationguards.hasApprovedQaReview');
        return CntQaReview::query()
            ->where('module_id', $moduleId)
            ->where('verdict', QaReviewVerdict::Approved->value)
            ->exists();
    }

    private function entitlementAllowsPublication(KbEntry $entry, string $moduleId, PublicationReport $report): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.publication.publicationguards.entitlementAllowsPublication');
        $schoolId = $this->resolveHolderSchoolId(entry: $entry);
        if ($schoolId === null) {
            $line = 'инв. 45 — n/a (platform-scope, держателя нет)';
            $report->entitlementOutcome = $line;
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
                action: 'content.module.publication.entitlement_na',
                schoolId: \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId(),
                objectType: 'cnt_module',
                objectId: $moduleId,
                payload: ['line' => $line],
            ));

            return true;
        }

        if (\ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Billing\Contracts\EntitlementPort::class)->creditGrant(schoolId: $schoolId) === null) {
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

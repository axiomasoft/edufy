<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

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
        $report = RuntimeOwnerAdmission::resolveCollaborator($this->context, ModulePublicationContext::class)->report;
        $moduleId = $snapshot['id'] ?? null;
        if (! is_string($moduleId) || $moduleId === '') {
            $report->blockingGuard = 'legal';
            $report->legalOutcome = 'blocked: module_id_missing';

            return false;
        }

        RuntimeOwnerAdmission::requireFor('content.application.content.publication.publicationguards.canPublish', 'content');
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
        $legal = RuntimeOwnerAdmission::resolveCollaborator($this->legalGate, LegalPublicationGate::class)->isCleared(kbEntryId: $kbEntryId);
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

        $ageRating = $module->age_rating;
        $ageBasis = $module->age_rating_basis;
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
        RuntimeOwnerAdmission::requireFor('content.application.content.publication.publicationguards.hasApprovedQaReview', 'content');

        return app(ModuleMaterialQa::class)->currentApproved($moduleId, RuntimeOwnerAdmission::resolveCollaborator($this->context, ModulePublicationContext::class)->scope) !== null;
    }

    private function entitlementAllowsPublication(KbEntry $entry, string $moduleId, PublicationReport $report): bool
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.publication.publicationguards.entitlementAllowsPublication', 'content');
        if ($entry->scope_type === null && $entry->scope_id === null
            && RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->isPlatform()) {
            $line = 'инв. 45 — n/a (platform-scope, держателя нет)';
            $report->entitlementOutcome = $line;
            RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
                action: 'content.module.publication.entitlement_na',
                schoolId: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId(),
                objectType: 'cnt_module',
                objectId: $moduleId,
                payload: ['line' => $line],
            ));

            return true;
        }

        // No foreign reads under the FSM lock. A legacy grant id proves neither expiry nor capture.
        $report->entitlementOutcome = 'blocked: current_entitlement_and_capture_unproved';

        return false;
    }
}

<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Local prerequisite only. The closed admission does not confer reviewer or publisher rights. */
final readonly class ModuleMaterialQa
{
    public function __construct(private TenantContext $tenant) {}

    public function record(string $moduleId, string $reviewerId, QaReviewVerdict $verdict, bool $consistencyOk, ?string $notes = null): CntQaReview
    {
        // Reuse the existing closed QA admission; never turn a named reviewer into an object right.
        OwnerAdmission::require('content.application.content.publication.publicationguards.hasApprovedQaReview');
        $scope = app(ModulePublicationScope::class)->prepare($moduleId);

        return DB::transaction(function () use ($moduleId, $reviewerId, $verdict, $consistencyOk, $notes, $scope): CntQaReview {
            $module = CntModule::query()->lockForUpdate()->findOrFail($moduleId);
            if ($module->status !== ContentModuleStatus::QaPending) {
                throw new LogicException('Module QA requires qa_pending.');
            }
            app(ModulePublicationScope::class)->assertCurrent($moduleId, $scope);
            $basis = CntModuleMaterialBasis::query()->firstOrCreate([
                'module_id' => $moduleId, 'material_revision' => $module->material_revision,
                'school_id' => $this->tenant->key()->storedId(),
            ]);
            // The SQL insert guard derives material, policy, scope and hashes from actual owner rows.
            $basis->refresh();

            return CntQaReview::query()->create([
                'module_id' => $moduleId, 'material_basis_id' => $basis->id,
                'reviewed_by' => $reviewerId, 'verdict' => $verdict->value,
                'consistency_ok' => $consistencyOk, 'notes' => $notes, 'reviewed_at' => now('UTC'),
            ]);
        });
    }

    public function currentApproved(string $moduleId, ?array $scope = null): ?CntQaReview
    {
        OwnerAdmission::require('content.application.content.publication.publicationguards.hasApprovedQaReview');

        if ($scope === null && DB::transactionLevel() === 0) {
            $scope = app(ModulePublicationScope::class)->prepare($moduleId);
        }

        return DB::transaction(function () use ($moduleId, $scope): ?CntQaReview {
            CntModule::query()->lockForUpdate()->findOrFail($moduleId);
            if ($scope === null) {
                $this->assertScope($moduleId);
            } else {
                app(ModulePublicationScope::class)->assertCurrent($moduleId, $scope);
            }
            // Latest bound decision wins, including rejection; legacy rows can never become approvals.
            $review = CntQaReview::query()->where('module_id', $moduleId)
                ->whereNotNull('material_basis_id')->orderByDesc('decision_sequence')->first();
            if ($review === null || $review->verdict !== QaReviewVerdict::Approved || ! $review->consistency_ok) {
                return null;
            }
            if (! CntModuleMaterialBasis::query()->whereKey($review->material_basis_id)
                ->where('school_id', $this->tenant->key()->storedId())->exists()) {
                return null;
            }
            $current = DB::selectOne('SELECT cnt_module_qa_current(?) AS current', [$review->id]);

            return $current?->current === true ? $review : null;
        });
    }

    private function assertScope(string $moduleId): void
    {
        $scope = DB::selectOne('SELECT e.scope_type, e.scope_id FROM cnt_modules m JOIN cnt_courses c ON c.id = m.course_id JOIN kb_entries e ON e.id = c.kb_entry_id WHERE m.id = ?', [$moduleId]);
        $key = $this->tenant->key();
        $valid = $scope !== null && match ($scope->scope_type) {
            'org_schools' => $key->storedId() !== null && $key->storedId() === $scope->scope_id,
            null => $scope->scope_id === null && $key->storedId() === null,
            // No class-school protocol is invented inside this SQL-only prerequisite.
            default => false,
        };
        if (! $valid) {
            throw new LogicException('Module QA requires the exact current owner school scope.');
        }
    }
}

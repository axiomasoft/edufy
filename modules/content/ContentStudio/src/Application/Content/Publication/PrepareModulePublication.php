<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Manifest\BuildProductionManifest;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntModulePublicationPreparation;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Freeze the final manifest BEFORE its final QA. No approval is copied or generated here. */
final readonly class PrepareModulePublication
{
    public function __construct(private BuildProductionManifest $builder, private ModuleMaterialQa $qa, private ModulePublicationScope $scopes) {}

    public function execute(string $moduleId): CntModulePublicationPreparation
    {
        OwnerAdmission::require('content.application.content.pipeline.firecontentmoduleedge.execute');
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Module provenance preparation requires no caller transaction.');
        }
        $scope = $this->scopes->prepare($moduleId);
        $module = CntModule::query()->findOrFail($moduleId);
        if ($module->status !== ContentModuleStatus::QaPending) {
            throw new LogicException('Module preparation requires qa_pending.');
        }
        $prepared = CntModulePublicationPreparation::query()->where('module_id', $moduleId)
            ->whereHas('materialBasis', fn ($q) => $q->where('material_revision', $module->material_revision))->first();
        if ($prepared !== null) {
            return $prepared;
        }
        $review = $this->qa->currentApproved($moduleId, $scope) ?? throw new LogicException('Current production QA is required before manifest preparation.');
        $manifest = $this->builder->forModule($moduleId)->toArray(); // Foreign provenance, outside every local lock.
        if ($this->scopes->prepare($moduleId) !== $scope) {
            throw new LogicException('Module school changed during provenance preparation.');
        }

        return DB::transaction(function () use ($moduleId, $module, $scope, $review, $manifest): CntModulePublicationPreparation {
            $locked = CntModule::query()->lockForUpdate()->findOrFail($moduleId);
            $this->scopes->assertCurrent($moduleId, $scope);
            if ($locked->status !== ContentModuleStatus::QaPending || $locked->material_revision !== $module->material_revision
                || $this->qa->currentApproved($moduleId, $scope)?->id !== $review->id) {
                throw new LogicException('Module material or QA changed during provenance preparation.');
            }
            // Named, closed owner writer; status stays qa_pending. This material write invalidates the old QA.
            CntModule::query()->whereKey($moduleId)->update(['production_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR)]);
            $locked->refresh();
            $basis = CntModuleMaterialBasis::query()->firstOrCreate([
                'module_id' => $moduleId, 'material_revision' => $locked->material_revision, 'school_id' => $scope['school_id'],
            ])->refresh();

            return CntModulePublicationPreparation::query()->create([
                'module_id' => $moduleId, 'material_basis_id' => $basis->id, 'source_qa_id' => $review->id, 'school_id' => $scope['school_id'],
            ]);
        });
    }
}

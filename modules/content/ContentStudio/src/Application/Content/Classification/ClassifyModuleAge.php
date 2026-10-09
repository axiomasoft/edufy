<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Classification;

use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;

final readonly class ClassifyModuleAge
{
    public function __construct(private AuditPort|false|null $audit = null) {}

    public function execute(string $moduleId, string $actorId, AgeRating $rating, string $basis): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.classification.classifymoduleage.execute');
        $basis = trim($basis);
        if ($basis === '') {
            throw new ModuleAgeClassificationException('Возрастная категория требует непустого внутреннего обоснования.');
        }

        DB::transaction(function () use ($moduleId, $actorId, $rating, $basis): void {
            $module = CntModule::query()->whereKey($moduleId)->lockForUpdate()->firstOrFail();

            if ($module->status === ContentModuleStatus::Published) {
                throw new ModuleAgeClassificationException('Повторная классификация опубликованного модуля запрещена.');
            }

            $previous = $module->age_rating?->value;

            $module->forceFill([
                'age_rating' => $rating->value,
                'age_rating_basis' => $basis,
                'age_rated_by' => $actorId,
                'age_rated_at' => now('UTC'),
            ])->save();

            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
                action: 'content.module.age_classified',
                actorId: $actorId,
                objectType: 'cnt_module',
                objectId: $moduleId,
                payload: [
                    'age_rating' => $rating->value,
                    'previous_age_rating' => $previous,
                ],
            ));
        });
    }
}

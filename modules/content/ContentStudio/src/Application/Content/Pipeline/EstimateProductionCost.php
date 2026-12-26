<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Ai\AgentCode;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class EstimateProductionCost
{
    public function __construct(private ProductionProvenance|false|null $provenance = null) {}

    /** @return array{total: string, per_agent: array<string, string>} */
    public function forModule(string $moduleId): array
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.estimateproductioncost.forModule', 'content');
        $sceneCount = VidScene::query()
            ->whereIn('storyboard_id', VidStoryboard::query()->where('module_id', $moduleId)->pluck('id'))
            ->count();

        $counts = [
            AgentCode::ContentVideoGen->value => max(1, $sceneCount),
            AgentCode::ContentTtsGen->value => max(1, $sceneCount),
            AgentCode::ContentConsistencyCheck->value => 1,
            AgentCode::ContentAssembly->value => 1,
        ];

        $perAgent = [];
        $total = '0.0000';
        foreach ($counts as $code => $runs) {
            $creditPrice = RuntimeOwnerAdmission::resolveCollaborator($this->provenance, ProductionProvenance::class)->agentCreditPrice($code);
            $price = $creditPrice !== null ? number_format((float) $creditPrice, 4, '.', '') : '0.0000';
            $line = bcmul($price, (string) $runs, 4);
            $perAgent[$code] = $line;
            $total = bcadd($total, $line, 4);
        }

        return ['total' => $total, 'per_agent' => $perAgent];
    }
}

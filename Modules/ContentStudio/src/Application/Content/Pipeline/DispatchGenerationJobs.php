<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use AiCore\Domain\Enums\AgentCode;
use Billing\Application\Gate\ReserveCredits;
use Billing\Contracts\CreditGateSubject;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Events\ProductionBlockedByCredits;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class DispatchGenerationJobs
{
    public function __construct(
        private EstimateProductionCost|false|null $estimate = null,
        private ReserveCredits|false|null $reserveCredits = null,
        private AgentRunnerGateway|false|null $agentRunner = null,
        private FireContentModuleEdge|false|null $edges = null,
        private ContentEvents|false|null $events = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): ?string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.dispatchgenerationjobs.execute');
        CntModule::query()->whereKey($moduleId)->firstOrFail();
        $sceneIds = VidScene::query()
            ->whereIn('storyboard_id', VidStoryboard::query()->where('module_id', $moduleId)->pluck('id'))
            ->pluck('id');

        $planned = [];
        foreach ($sceneIds as $sceneId) {
            if (! is_string($sceneId)) {
                continue;
            }
            $sceneRequest = new GenerationRequest(moduleId: $moduleId, sceneId: $sceneId, promptPayload: ['scene_id' => $sceneId]);
            $planned[] = ['jobType' => VidJobType::VideoGen, 'sceneId' => $sceneId, 'request' => $sceneRequest];
            $planned[] = ['jobType' => VidJobType::Tts, 'sceneId' => $sceneId, 'request' => $sceneRequest];
        }

        if ($planned === []) {
            return null;
        }

        foreach ($planned as $item) {
            $gate = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->agentRunner, \ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway::class)->authorizeVidJob(
                jobType: $item['jobType'],
                moduleId: $moduleId,
                scopeIds: $scopeIds,
            );
            if (! $gate->allowed) {
                return null;
            }
        }

        $cost = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->estimate, \ContentStudio\Application\Content\Pipeline\EstimateProductionCost::class)->forModule(moduleId: $moduleId);
        if (! $this->canAfford(schoolId: $schoolId, estimate: $cost['total'])) {
            \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \ContentStudio\Application\Content\Pipeline\ContentEvents::class)->publish(
                class: ProductionBlockedByCredits::class,
                payload: ['module_id' => $moduleId, 'estimate' => (float) $cost['total']],
                actorId: $actorId,
            );

            return null;
        }

        foreach ($planned as $item) {
            $outcome = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->agentRunner, \ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway::class)->dispatchVidJob(
                jobType: $item['jobType'],
                moduleId: $moduleId,
                sceneId: $item['sceneId'],
                schoolId: $schoolId,
                request: $item['request'],
                scopeIds: $scopeIds,
                actorId: $actorId,
            );
            if (! $outcome->accepted()) {
                return null;
            }
        }

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->edges, \ContentStudio\Application\Content\Pipeline\FireContentModuleEdge::class)->execute(edge: 'module.generate', moduleId: $moduleId, actorId: $actorId);
    }

    private function canAfford(string $schoolId, string $estimate): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.dispatchgenerationjobs.canAfford');
        if (! is_numeric($estimate)) {
            throw new LogicException('Production estimate must be numeric.');
        }
        /** @var numeric-string $estimate */
        if (bccomp($estimate, '0', 4) <= 0) {
            return true;
        }

        $subject = new CreditGateSubject(schoolId: $schoolId);
        try {
            DB::transaction(function () use ($subject, $estimate): void {
                $decision = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->reserveCredits, \Billing\Application\Gate\ReserveCredits::class)->execute(
                    subject: $subject,
                    agentCode: AgentCode::ContentVideoGen->value,
                    estimate: $estimate,
                );
                if ($decision->isDenied()) {
                    throw new LogicException('content.production.blocked_by_credits');
                }

                throw new LogicException('content.production.credit_probe_rollback');
            });
        } catch (LogicException $exception) {
            return $exception->getMessage() === 'content.production.credit_probe_rollback';
        }

    }
}

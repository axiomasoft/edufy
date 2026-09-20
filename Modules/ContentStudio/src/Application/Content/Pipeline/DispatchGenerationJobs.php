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
        private EstimateProductionCost $estimate,
        private ReserveCredits $reserveCredits,
        private AgentRunnerGateway $agentRunner,
        private FireContentModuleEdge $edges,
        private ContentEvents $events,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): ?string
    {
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
            $gate = $this->agentRunner->authorizeVidJob(
                jobType: $item['jobType'],
                moduleId: $moduleId,
                scopeIds: $scopeIds,
            );
            if (! $gate->allowed) {
                return null;
            }
        }

        $cost = $this->estimate->forModule(moduleId: $moduleId);
        if (! $this->canAfford(schoolId: $schoolId, estimate: $cost['total'])) {
            $this->events->publish(
                class: ProductionBlockedByCredits::class,
                payload: ['module_id' => $moduleId, 'estimate' => (float) $cost['total']],
                actorId: $actorId,
            );

            return null;
        }

        foreach ($planned as $item) {
            $outcome = $this->agentRunner->dispatchVidJob(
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

        return $this->edges->execute(edge: 'module.generate', moduleId: $moduleId, actorId: $actorId);
    }

    private function canAfford(string $schoolId, string $estimate): bool
    {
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
                $decision = $this->reserveCredits->execute(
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

<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Ai\AgentCode;
use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Events\ProductionBlockedByCredits;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class DispatchGenerationJobs
{
    public function __construct(
        private EstimateProductionCost|false|null $estimate = null,
        private CreditReservations|false|null $reserveCredits = null,
        private AgentRunnerGateway|false|null $agentRunner = null,
        private FireContentModuleEdge|false|null $edges = null,
        private ContentEvents|false|null $events = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): ?string
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.dispatchgenerationjobs.execute', 'content');
        if (config('contentstudio.billing.enabled', false) !== false) {
            return app(DispatchGenerationIntent::class)->execute($moduleId, $schoolId, $scopeIds, $actorId);
        }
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
            $gate = RuntimeOwnerAdmission::resolveCollaborator($this->agentRunner, AgentRunnerGateway::class)->authorizeVidJob(
                jobType: $item['jobType'],
                moduleId: $moduleId,
                scopeIds: $scopeIds,
            );
            if (! $gate->allowed) {
                return null;
            }
        }

        $cost = RuntimeOwnerAdmission::resolveCollaborator($this->estimate, EstimateProductionCost::class)->forModule(moduleId: $moduleId);
        if (! $this->canAfford(schoolId: $schoolId, estimate: $cost['total'])) {
            RuntimeOwnerAdmission::resolveCollaborator($this->events, ContentEvents::class)->publish(
                class: ProductionBlockedByCredits::class,
                payload: ['module_id' => $moduleId, 'estimate' => (float) $cost['total']],
                actorId: $actorId,
            );

            return null;
        }

        foreach ($planned as $item) {
            $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->agentRunner, AgentRunnerGateway::class)->dispatchVidJob(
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

        return RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.generate', moduleId: $moduleId, actorId: $actorId);
    }

    private function canAfford(string $schoolId, string $estimate): bool
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.dispatchgenerationjobs.canAfford', 'content');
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
                $decision = RuntimeOwnerAdmission::resolveCollaborator($this->reserveCredits, CreditReservations::class)->reserve(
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

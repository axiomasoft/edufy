<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Content\Providers\DispatchVidGenerationJob;
use ContentStudio\Application\Ports\Ai\AgentCode;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentRunRequest;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservationRelease;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Events\ProductionBlockedByCredits;
use ContentStudio\Domain\Content\Models\CntGenerationIntent;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Edufy\Wire\Client\CallContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Opt-in caller of the prepared owners. Every network phase resumes committed identities, never a new charge. */
final readonly class DispatchGenerationIntent
{
    public function __construct(
        private TenantContext $tenant,
        private AgentRunnerGateway $gateway,
        private DispatchVidGenerationJob $dispatch,
        private FireContentModuleEdge $edges,
        private ContentEvents $events,
    ) {}

    /** @param array<string, string> $scopeIds */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId): ?string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Generation intent IO requires no caller transaction.');
        }
        if (! app()->environment('local', 'testing')) {
            throw new CapabilityUnavailable('content.billing.consumer', 'content', 'p410_acceptance_required');
        }
        RuntimeOwnerAdmission::requireFor('content.billing.consumer', 'content');
        if (config('contentstudio.billing.enabled') !== true || $actorId === null
            || $this->tenant->key()->type !== 'school' || $this->tenant->key()->id !== $schoolId
            || ($scopeIds['school'] ?? null) !== $schoolId) {
            throw new LogicException('Generation requires the exact school and actor.');
        }
        ksort($scopeIds);
        $plan = $this->plan($moduleId, $schoolId);
        if ($plan['scenes'] === []) {
            return null;
        }
        $hash = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
        $intent = DB::transaction(function () use ($moduleId, $schoolId, $actorId, $scopeIds, $plan, $hash): CntGenerationIntent {
            $module = CntModule::query()->lockForUpdate()->findOrFail($moduleId);
            $intent = CntGenerationIntent::query()->where('module_id', $moduleId)->where('school_id', $schoolId)->where('plan_hash', $hash)->first();
            if ($intent !== null) {
                if ($intent->actor_id !== $actorId || $intent->scope_ids != $scopeIds) {
                    throw new LogicException('Generation intent actor or scope changed.');
                }

                return $intent;
            }
            if ($module->status !== ContentModuleStatus::Storyboarded
                || CntGenerationIntent::query()->where('module_id', $moduleId)->where('school_id', $schoolId)
                    ->whereNotIn('state', ['done', 'denied'])->exists()) {
                throw new LogicException('Resolve the existing generation intent before replacing its plan.');
            }
            $credential = request()->bearerToken();
            if ($credential === null || trim($credential) === '') {
                throw new CapabilityUnavailable('content.generation', 'content', 'actor_credential_required');
            }
            $jobs = [];
            foreach ($plan['scenes'] as $scene) {
                foreach ([VidJobType::VideoGen, VidJobType::Tts] as $type) {
                    $jobs[] = ['type' => $type->value, 'scene_id' => $scene['id'], 'operation_id' => CallContext::uuid(), 'job_id' => null];
                }
            }

            return CntGenerationIntent::query()->create([
                'module_id' => $moduleId, 'school_id' => $schoolId, 'actor_id' => $actorId,
                'plan_hash' => $hash, 'plan' => $plan, 'scope_ids' => $scopeIds, 'jobs' => $jobs, 'state' => 'estimating',
                'contexts' => ['correlation_id' => CallContext::uuid(), 'reserve' => CallContext::uuid(),
                    'release' => CallContext::uuid(), 'prices' => CallContext::uuid(), 'actor_credential' => $credential],
            ]);
        });
        $this->assertCurrent($intent);
        if ($intent->state === 'done') {
            return $intent->result;
        }
        if ($intent->state === 'denied') {
            return null;
        }
        // Never retry an uncertain command beyond the owner's 30-day HTTP replay guarantee.
        if ($intent->created_at->lt(now()->subDays(29))) {
            throw new LogicException('Generation intent requires reconciliation before the replay window expires.');
        }
        $reserve = app()->makeWith(CreditReservations::class, ['context' => $this->context($intent, 'commerce', 'reservations.reserve', 'reserve')]);
        $release = app()->makeWith(CreditReservationRelease::class, ['context' => $this->context($intent, 'commerce', 'reservations.release', 'release')]);
        if (! $this->authorize($intent)) {
            return null;
        }
        if ($intent->estimate === null) {
            // Pricing is a read. Its identity already exists; all mutating IO waits for the committed quote.
            $prices = app()->makeWith(ProductionProvenance::class, ['context' => $this->context($intent, 'ai', 'agents.read', 'prices')]);
            $cost = (new EstimateProductionCost($prices))->forModule($moduleId);
            if (preg_match('/^[0-9]+\.[0-9]{4}$/D', $cost['total']) !== 1) {
                throw new LogicException('Production estimate must be an exact non-negative decimal.');
            }
            $intent = $this->locked($intent, function (CntGenerationIntent $row) use ($cost): void {
                if ($row->estimate === null) {
                    $row->update(['estimate' => $cost['total'], 'state' => bccomp($cost['total'], '0', 4) === 0 ? 'affordable' : 'prepared']);
                }
            });
        }
        if (in_array($intent->state, ['prepared', 'reserving'], true)) {
            $intent = $this->locked($intent, function (CntGenerationIntent $row): void {
                if ($row->state === 'prepared') {
                    $row->update(['state' => 'reserving']);
                }
            });
            $decision = $reserve->reserve(new CreditGateSubject(schoolId: $schoolId), AgentCode::ContentVideoGen->value, $intent->estimate);
            $intent = $this->locked($intent, function (CntGenerationIntent $row) use ($decision): void {
                if ($row->state !== 'reserving') {
                    return;
                }
                if ($decision->isDenied()) {
                    $row->update(['state' => 'denied']);
                    $this->events->publish(ProductionBlockedByCredits::class,
                        ['module_id' => $row->module_id, 'estimate' => (float) $row->estimate], $row->actor_id);
                } else {
                    if ($decision->reservationId === null || $decision->leaseExpiresAt === null) {
                        throw new LogicException('A confirmed remote reservation handle is required.');
                    }
                    $row->update(['reservation_id' => $decision->reservationId, 'lease_expires_at' => $decision->leaseExpiresAt, 'state' => 'reserved']);
                }
            });
        }
        if ($intent->state === 'denied') {
            return null;
        }
        if (in_array($intent->state, ['reserved', 'releasing'], true)) {
            $intent = $this->locked($intent, function (CntGenerationIntent $row): void {
                if ($row->state === 'reserved') {
                    $row->update(['state' => 'releasing']);
                }
            });
            // A known hold is released, never captured here. Unknown release also prevents generation.
            $release->release(new CreditGateSubject(schoolId: $schoolId), $intent->reservation_id);
            $intent = $this->locked($intent, function (CntGenerationIntent $row): void {
                if ($row->state === 'releasing') {
                    $row->update(['state' => now()->gte($row->lease_expires_at) ? 'expired' : 'affordable']);
                }
            });
        }
        if ($intent->state === 'expired') {
            throw new LogicException('Expired affordability evidence requires reconciliation; no generation dispatched.');
        }
        foreach ($intent->jobs as $index => $job) {
            if ($job['job_id'] !== null) {
                continue;
            }
            $this->assertCurrent($intent);
            if (! $this->authorize($intent)) {
                return null;
            }
            RuntimeOwnerAdmission::requireFor('content.infrastructure.pipeline.agentrunnergateway.runAgent', 'content');
            RuntimeOwnerAdmission::requireFor('content.infrastructure.pipeline.agentrunnergateway.dispatchVidJob', 'content');
            $type = VidJobType::from($job['type']);
            $runner = app()->makeWith(AgentRunner::class, ['context' => $this->context($intent, 'ai', 'runs.request', $job['operation_id'])]);
            $handle = $runner->run(new AgentRunRequest(
                agentCode: $type === VidJobType::VideoGen ? AgentCode::ContentVideoGen->value : AgentCode::ContentTtsGen->value,
                schoolId: $schoolId, input: ['prompt' => json_encode(['scene_id' => $job['scene_id']], JSON_THROW_ON_ERROR)],
                subjectType: 'vid_scenes', subjectId: $job['scene_id'], initiatedBy: $intent->actor_id,
            ));
            // The owner replays the same task after a crash/lost response. Local job and receipt commit together.
            $intent = $this->locked($intent, function (CntGenerationIntent $row) use ($index, $job, $type, $handle): void {
                $jobs = $row->jobs;
                if ($jobs[$index]['job_id'] !== null) {
                    return;
                }
                $outcome = $this->dispatch->execute($type, $row->module_id, $job['scene_id'], $handle->taskId,
                    new GenerationRequest(moduleId: $row->module_id, sceneId: $job['scene_id'], promptPayload: ['scene_id' => $job['scene_id']]), $row->scope_ids);
                if (! $outcome->accepted()) {
                    throw new LogicException('Generation job admission changed after AI admission; retry the same task.');
                }
                $jobs[$index]['job_id'] = $outcome->job->jobId;
                $row->update(['jobs' => $jobs, 'state' => 'dispatching']);
            });
        }
        $intent = $this->locked($intent, function (CntGenerationIntent $row): void {
            if ($row->state !== 'done') {
                $result = $this->edges->execute('module.generate', $row->module_id, $row->actor_id);
                $row->update(['result' => $result, 'state' => 'done']);
            }
        });

        return $intent->result;
    }

    private function context(CntGenerationIntent $intent, string $owner, string $purpose, string $operation): CallContext
    {
        $contexts = $intent->contexts;

        return new CallContext($contexts[$operation] ?? $operation, $contexts['correlation_id'],
            ['type' => 'school', 'owner' => $owner, 'id' => $intent->school_id, 'purpose' => $purpose],
            $contexts['actor_credential'], causationId: $intent->id, reason: 'content production');
    }

    /** @return array<string, mixed> */
    private function plan(string $moduleId, string $schoolId): array
    {
        $module = CntModule::query()->with('course.kbEntry')->findOrFail($moduleId);
        $entry = $module->course?->kbEntry ?? throw new LogicException('Module scope is incomplete.');
        if (($entry->scope_type === 'org_schools' && $entry->scope_id !== $schoolId)
            || ! in_array($entry->scope_type, [null, 'org_schools', 'org_classes'], true)
            || ($entry->scope_type === null && $entry->scope_id !== null)) {
            throw new LogicException('Module does not belong to the generation school.');
        }
        $boards = VidStoryboard::query()->where('module_id', $moduleId)->orderBy('id')->get();

        return ['scope_type' => $entry->scope_type, 'scope_id' => $entry->scope_id,
            'course_id' => $module->course_id, 'style_profile_id' => $module->course->style_profile_id,
            'storyboards' => $boards->toArray(),
            'scenes' => VidScene::query()->whereIn('storyboard_id', $boards->modelKeys())->orderBy('id')->get()->toArray()];
    }

    private function assertCurrent(CntGenerationIntent $intent): void
    {
        if ($this->tenant->key()->type !== 'school' || $this->tenant->key()->id !== $intent->school_id
            || ! hash_equals($intent->plan_hash, hash('sha256', json_encode($this->plan($intent->module_id, $intent->school_id), JSON_THROW_ON_ERROR)))) {
            throw new LogicException('Generation intent material or tenant changed.');
        }
    }

    private function authorize(CntGenerationIntent $intent): bool
    {
        if ($intent->plan['scope_type'] === 'org_classes'
            && app(ClassDirectory::class)->schoolIdOfClass($intent->plan['scope_id']) !== $intent->school_id) {
            throw new LogicException('Generation class belongs to a different school.');
        }
        foreach ($intent->jobs as $job) {
            if (! $this->gateway->authorizeVidJob(VidJobType::from($job['type']), $intent->module_id, $intent->scope_ids)->allowed) {
                return false;
            }
        }

        return true;
    }

    private function locked(CntGenerationIntent $intent, \Closure $change): CntGenerationIntent
    {
        return DB::transaction(function () use ($intent, $change): CntGenerationIntent {
            CntModule::query()->whereKey($intent->module_id)->lockForUpdate()->firstOrFail();
            $row = CntGenerationIntent::query()->where('school_id', $intent->school_id)->lockForUpdate()->findOrFail($intent->id);
            $this->assertCurrent($row);
            $change($row);

            return $row->refresh();
        });
    }
}
